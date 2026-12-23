<?php

namespace App\Domain\Compensation\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Compensation\Events\CompensationEvent;
use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Models\SalaryStructureComponent;
use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Payroll\Contracts\PayrollClosureReader;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\StructureFormulas;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Phase 11 — versioned compensation structures (§6). A structure is an identity (code, name); its
 * composition is a series of effective-dated versions:
 *
 *   draft ──submit──► pending_approval ──approve (another person)──► scheduled ──(its date)──► active ──► superseded
 *     ▲                     │
 *     └──── return ─────────┘                       archive: drafts, pending versions, superseded versions
 *
 * Approval closes the previous version the day before and never reaches into a finalized payroll
 * period, so historical payroll keeps resolving to the composition in force at the time. Payroll reads
 * versions only through CompensationOutput.
 */
final class CompensationStructures
{
    /** At most this many employees named on one structure version (a larger group is a department, grade, …). */
    public const MAX_NAMED = 2000;

    public function __construct(private readonly AuditRecorder $audit, private readonly PayrollClosureReader $closure, private readonly StructureFormulas $formulas) {}

    /** @param  array<string, mixed>  $data  name, code, description, effective_from, currency, pay_frequency, company_id, grade_ids, applicability, employee_ids, parameters, components */
    public function create(array $data, User $actor): SalaryStructure
    {
        $this->authorise($actor, 'compensation.configure');
        foreach (['name', 'code'] as $field) {
            if (blank($data[$field] ?? null)) {
                throw new CompensationRuleViolation("A structure needs a {$field}.");
            }
        }
        if (SalaryStructure::query()->where('code', strtoupper(trim((string) $data['code'])))->exists()) {
            throw new CompensationRuleViolation('A structure with that code already exists.');
        }

        return DB::transaction(function () use ($data, $actor) {
            $structure = SalaryStructure::query()->create(['name' => $data['name'], 'code' => $data['code'], 'description' => $data['description'] ?? null, 'status' => 'active']);
            $version = SalaryStructureVersion::query()->create([
                'salary_structure_id' => $structure->id, 'version' => 1, 'status' => 'draft', 'prepared_by' => $actor->id,
                ...$this->definition($data + ['effective_from' => now()->toDateString()]),
            ]);
            if (! empty($data['components'])) {
                $this->writeComponents($version, $data['components']);
                $this->fillBalancingFormula($version);
                $this->assertFormulas($version);
            }

            return $structure;
        });
    }

    /** A correction or change: a new draft version copied from the latest approved one. */
    public function newVersion(SalaryStructure $structure, User $actor, CarbonInterface|string|null $from = null): SalaryStructureVersion
    {
        $this->authorise($actor, 'compensation.configure');

        return DB::transaction(function () use ($structure, $actor, $from) {
            SalaryStructure::query()->whereKey($structure->id)->lockForUpdate()->firstOrFail();
            if (SalaryStructureVersion::query()->where('salary_structure_id', $structure->id)->whereIn('status', ['draft', 'pending_approval'])->exists()) {
                throw new CompensationRuleViolation('This structure already has a version in preparation.');
            }
            $latest = SalaryStructureVersion::query()->where('salary_structure_id', $structure->id)->whereIn('status', SalaryStructureVersion::APPROVED)->orderByDesc('version')->with('components')->first();
            $number = (int) SalaryStructureVersion::query()->where('salary_structure_id', $structure->id)->max('version') + 1;
            $start = $from ? Carbon::parse($from) : Carbon::today()->max($latest ? $latest->effective_from->copy()->addDay() : Carbon::today());
            $version = SalaryStructureVersion::query()->create([
                'salary_structure_id' => $structure->id, 'version' => $number, 'status' => 'draft', 'prepared_by' => $actor->id,
                'effective_from' => $start->toDateString(), 'currency' => $latest?->currency ?? 'INR', 'pay_frequency' => $latest?->pay_frequency ?? 'monthly',
                'company_id' => $latest?->company_id, 'grade_ids' => $latest?->grade_ids, 'applicability' => $latest?->applicability, 'employee_ids' => $latest?->employeeIds() ?: null, 'parameters' => $latest?->parameters,
                'balancing_component_id' => $latest?->balancingComponentId(), 'ctc_mode' => $latest?->formulaOptions()['ctc_mode'] ?? 'ctc',
                ...($latest?->ctcChoices() ?? []),
            ]);
            $this->writeComponents($version, ($latest?->components ?? collect())->map(fn (SalaryStructureComponent $c) => $c->only(['salary_component_id', 'formula_override', 'pay_nature', 'frequency', 'sort_order']))->all());

            return $version;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function updateDraft(SalaryStructureVersion $version, array $data, User $actor): SalaryStructureVersion
    {
        $this->authorise($actor, 'compensation.configure');
        $this->assertStatus($version, ['draft']);
        DB::transaction(function () use ($version, $data) {
            $version->update($this->definition($data + $version->only(['effective_from', 'currency', 'pay_frequency', 'company_id', 'grade_ids', 'applicability', 'parameters', 'change_note']) + ['employee_ids' => $version->employeeIds()] + $version->formulaOptions()));
            if (array_key_exists('components', $data)) {
                $this->writeComponents($version, (array) $data['components']);
            }
            $this->fillBalancingFormula($version);
            $this->assertFormulas($version);
        });

        return $version->refresh();
    }

    public function submit(SalaryStructureVersion $version, User $actor): SalaryStructureVersion
    {
        $this->authorise($actor, 'compensation.configure');

        return $this->transition($version, ['draft'], function (SalaryStructureVersion $version) use ($actor) {
            if ($version->components()->doesntExist()) {
                throw new CompensationRuleViolation('A structure version needs at least one component.');
            }
            $this->assertFormulas($version);
            $version->update(['status' => 'pending_approval', 'submitted_at' => now(), 'prepared_by' => $version->prepared_by ?? $actor->id]);
            $this->audit->record(AuditAction::Submitted, 'compensation', $version, [['field' => 'status', 'before' => 'draft', 'after' => 'pending_approval']], null, actor: $actor, effectiveDate: $version->effective_from);
        });
    }

    public function approve(SalaryStructureVersion $version, User $actor, ?string $note = null): SalaryStructureVersion
    {
        $this->authorise($actor, 'compensation.approve');
        if ((int) $version->prepared_by === (int) $actor->id) {
            throw new CompensationRuleViolation('The person who prepared a structure version cannot approve it.');
        }

        return $this->transition($version, ['pending_approval'], function (SalaryStructureVersion $version) use ($actor, $note) {
            SalaryStructure::query()->whereKey($version->salary_structure_id)->lockForUpdate()->firstOrFail();
            if ((int) $version->prepared_by === (int) $actor->id) {
                throw new CompensationRuleViolation('The person who prepared a structure version cannot approve it.');
            }
            $from = $version->effective_from->copy()->startOfDay();
            $closed = $this->closure->latestClosedPeriodEnd();
            if ($closed !== null && $from->lte($closed)) {
                throw new CompensationRuleViolation('Payroll is finalized through '.Carbon::parse($closed)->toDateString().'; a structure version from '.$from->toDateString().' would change a closed payroll period.');
            }
            $approved = SalaryStructureVersion::query()->where('salary_structure_id', $version->salary_structure_id)->whereIn('status', SalaryStructureVersion::APPROVED)->orderBy('effective_from')->lockForUpdate()->get();
            if ($approved->contains(fn (SalaryStructureVersion $v) => $v->effective_from->gte($from))) {
                throw new CompensationRuleViolation('A structure version must start after every approved version (latest from '.$approved->last()->effective_from->toDateString().').');
            }
            $previous = $approved->last();
            $dueNow = $from->lte(now()->startOfDay());
            if ($previous && ($previous->effective_to === null || $previous->effective_to->gte($from))) {
                $previous->update(['effective_to' => $from->copy()->subDay(), ...($dueNow && $previous->status === 'active' ? ['status' => 'superseded'] : [])]);
            }
            $version->update(['status' => $dueNow ? 'active' : 'scheduled', 'approved_by' => $actor->id, 'approved_at' => now(), 'decision_note' => $note ?: null, 'checksum' => $this->checksum($version)]);
            $this->audit->record(AuditAction::Approved, 'compensation', $version, [['field' => 'status', 'before' => 'pending_approval', 'after' => $version->status]], null, actor: $actor, effectiveDate: $from, metadata: ['structure' => $version->structure?->code, 'version' => $version->version]);
            CompensationEvent::dispatch('compensation.structure.approved', null, $version, ['structure' => $version->structure?->code, 'version' => $version->version, 'effective_date' => $from->toDateString()], array_filter([(int) $version->prepared_by]));
        });
    }

    public function returnToDraft(SalaryStructureVersion $version, User $actor, string $note): SalaryStructureVersion
    {
        $this->authorise($actor, 'compensation.approve');
        if (trim($note) === '') {
            throw new CompensationRuleViolation('Returning a structure version needs a note.');
        }

        return $this->transition($version, ['pending_approval'], function (SalaryStructureVersion $version) use ($actor, $note) {
            $version->update(['status' => 'draft', 'submitted_at' => null, 'decision_note' => $note]);
            $this->audit->record(AuditAction::Rejected, 'compensation', $version, [['field' => 'status', 'before' => 'pending_approval', 'after' => 'draft']], $note, actor: $actor);
        });
    }

    public function archive(SalaryStructureVersion $version, User $actor, string $reason): SalaryStructureVersion
    {
        $this->authorise($actor, 'compensation.configure');
        if (trim($reason) === '') {
            throw new CompensationRuleViolation('Archiving a structure version needs a reason.');
        }

        return $this->transition($version, ['draft', 'pending_approval', 'superseded'], function (SalaryStructureVersion $version) use ($actor, $reason) {
            $before = $version->status;
            $version->update(['status' => 'archived', 'archived_at' => now()]);
            $this->audit->record(AuditAction::Archive, 'compensation', $version, [['field' => 'status', 'before' => $before, 'after' => 'archived']], $reason, actor: $actor);
        });
    }

    /**
     * Owner, 2026-12-23: a structure's current version in force from an earlier date — the correction for a version approved
     * with too late a start while no payroll on those months is finalised (a workspace being set up). The current version
     * keeps its setup and its approval and starts on the date. The approved versions it then covers are archived, and so is
     * an earlier one no salary on the structure falls in; an earlier one a salary falls in ends the day before. Versions are
     * archived, never deleted. Refused when a finalised payroll period ends on or after the date, or while the structure has
     * a draft or a version awaiting approval. With $apply false, only the plan. Audited.
     *
     * @return array{current: SalaryStructureVersion, was_from: string, from: string, archive: list<SalaryStructureVersion>, close: list<SalaryStructureVersion>}
     */
    public function restartFrom(SalaryStructure $structure, CarbonInterface|string $from, User $actor, string $reason, bool $apply = true): array
    {
        $this->authorise($actor, 'compensation.approve');
        if (trim($reason) === '') {
            throw new CompensationRuleViolation('Starting a structure version earlier needs a reason.');
        }
        $from = Carbon::parse($from)->startOfDay();

        return DB::transaction(function () use ($structure, $from, $actor, $reason, $apply) {
            SalaryStructure::query()->whereKey($structure->id)->lockForUpdate()->firstOrFail();
            $versions = SalaryStructureVersion::query()->where('salary_structure_id', $structure->id)->orderBy('effective_from')->orderBy('version')->lockForUpdate()->get();
            if (($open = $versions->first(fn (SalaryStructureVersion $v) => in_array($v->status, ['draft', 'pending_approval'], true))) !== null) {
                throw new CompensationRuleViolation('Version '.$open->version.' is '.str_replace('_', ' ', $open->status).': approve or archive it first.');
            }
            $current = $versions->first(fn (SalaryStructureVersion $v) => $v->status === 'active');
            if ($current === null) {
                throw new CompensationRuleViolation($structure->code.' has no version in force today.');
            }
            if ($from->gte($current->effective_from)) {
                throw new CompensationRuleViolation('Version '.$current->version.' already starts on '.$current->effective_from->toDateString().'; the date must be earlier.');
            }
            $closed = $this->closure->latestClosedPeriodEnd();
            if ($closed !== null && $from->lte($closed)) {
                throw new CompensationRuleViolation('Payroll is finalized through '.Carbon::parse($closed)->toDateString().'; version '.$current->version.' from '.$from->toDateString().' would change a closed payroll period.');
            }

            $dayBefore = $from->copy()->subDay();
            $archive = [];
            $close = [];
            foreach ($versions as $version) {
                if ($version->is($current) || ! in_array($version->status, ['active', 'superseded'], true)) {
                    continue;
                }
                if ($version->effective_from->gte($from)) {
                    $archive[] = $version; // wholly covered by the current version once it starts on the date

                    continue;
                }
                $end = $version->effective_to === null || $version->effective_to->gt($dayBefore) ? $dayBefore : $version->effective_to;
                $inUse = EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->where('salary_structure_id', $structure->id)->where('status', 'active')
                    ->whereDate('effective_from', '<=', $end->toDateString())
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $version->effective_from->toDateString()))->exists();
                if (! $inUse) {
                    $archive[] = $version;
                } elseif ($version->effective_to === null || $version->effective_to->gt($dayBefore)) {
                    $close[] = $version;
                }
            }
            $plan = ['current' => $current, 'was_from' => $current->effective_from->toDateString(), 'from' => $from->toDateString(), 'archive' => $archive, 'close' => $close];
            if (! $apply) {
                return $plan;
            }

            SalaryStructureVersion::correctingDates(function () use ($current, $from, $dayBefore, $archive, $close, $actor, $reason, $plan) {
                foreach ($archive as $version) {
                    $before = $version->status;
                    $version->withAuditReason($reason)->update(['status' => 'archived', 'archived_at' => now()]);
                    $this->audit->record(AuditAction::Archive, 'compensation', $version, [['field' => 'status', 'before' => $before, 'after' => 'archived']], $reason, actor: $actor,
                        metadata: ['structure' => $version->structure?->code, 'version' => $version->version, 'replaced_by_version' => $current->version]);
                }
                foreach ($close as $version) {
                    $before = $version->effective_to?->toDateString();
                    $version->withAuditReason($reason)->update(['effective_to' => $dayBefore->toDateString()]);
                    $this->audit->record(AuditAction::Corrected, 'compensation', $version, [['field' => 'effective_to', 'before' => $before, 'after' => $dayBefore->toDateString()]], $reason, actor: $actor,
                        effectiveDate: $dayBefore, metadata: ['structure' => $version->structure?->code, 'version' => $version->version]);
                }
                $current->effective_from = $from;
                $current->checksum = $this->checksum($current);
                $current->withAuditReason($reason)->save();
                $this->audit->record(AuditAction::Corrected, 'compensation', $current, [['field' => 'effective_from', 'before' => $plan['was_from'], 'after' => $plan['from']]], $reason, actor: $actor,
                    effectiveDate: $from, metadata: ['structure' => $current->structure?->code, 'version' => $current->version, 'archived_versions' => array_map(fn (SalaryStructureVersion $v) => $v->version, $archive)]);
            });

            return ['current' => $current->refresh()] + $plan;
        });
    }

    /** Scheduled versions whose date has come become active; the version they follow is superseded. */
    public function promoteDue(CarbonInterface|string|null $on = null): int
    {
        $day = Carbon::parse($on ?? now())->toDateString();
        $count = 0;
        SalaryStructureVersion::query()->where('status', 'scheduled')->where('effective_from', '<=', $day.' 23:59:59')->orderBy('effective_from')->pluck('id')
            ->each(function (int $id) use (&$count) {
                try {
                    DB::transaction(function () use ($id, &$count) {
                        $version = SalaryStructureVersion::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                        if ($version->status !== 'scheduled') {
                            return;
                        }
                        SalaryStructureVersion::query()->where('salary_structure_id', $version->salary_structure_id)->where('status', 'active')->where('effective_from', '<', $version->effective_from->toDateString())
                            ->get()->each(fn (SalaryStructureVersion $v) => $v->update(['status' => 'superseded']));
                        $version->update(['status' => 'active']);
                        $count++;
                    });
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $count;
    }

    /** The approved version of a structure in force on a date (null when none). */
    public function versionOn(SalaryStructure|int $structure, CarbonInterface|string|null $date = null): ?SalaryStructureVersion
    {
        return SalaryStructureVersion::query()->where('salary_structure_id', $structure instanceof SalaryStructure ? $structure->id : $structure)
            ->whereIn('status', SalaryStructureVersion::APPROVED)->effectiveOn($date)->orderByDesc('effective_from')->first();
    }

    /** @return array<string, mixed> */
    private function definition(array $data): array
    {
        try {
            $from = Carbon::parse((string) ($data['effective_from'] ?? ''))->toDateString();
        } catch (Throwable) {
            throw new CompensationRuleViolation('A valid effective date is required.');
        }
        $currency = strtoupper(trim((string) ($data['currency'] ?? 'INR')));
        if (! in_array($currency, config('humiq.compensation.currencies', []), true)) {
            throw new CompensationRuleViolation("[{$currency}] is not a supported ISO 4217 currency.");
        }
        $frequency = (string) ($data['pay_frequency'] ?? 'monthly');
        if (! array_key_exists($frequency, config('humiq.compensation.pay_frequencies', []))) {
            throw new CompensationRuleViolation("Pay frequency [{$frequency}] is not supported by Payroll.");
        }
        if (filled($data['company_id'] ?? null) && ! Company::query()->whereKey($data['company_id'])->exists()) {
            throw new CompensationRuleViolation('That company does not exist.');
        }
        $grades = array_values(array_unique(array_map('intval', array_filter((array) ($data['grade_ids'] ?? [])))));
        if ($grades !== [] && Grade::query()->whereIn('id', $grades)->count() !== count($grades)) {
            throw new CompensationRuleViolation('A grade in the applicability list does not exist.');
        }

        // HROne setup parity BP-2: the CTC mode and the balancing component (checked against the lines in assertFormulas).
        $mode = (string) ($data['ctc_mode'] ?? 'ctc');
        if (! array_key_exists($mode, SalaryStructureVersion::CTC_MODES)) {
            throw new CompensationRuleViolation("[{$mode}] is not a CTC mode.");
        }
        $balancing = filled($data['balancing_component_id'] ?? null) ? (int) $data['balancing_component_id'] : null;
        if ($balancing !== null && ! SalaryComponent::query()->whereKey($balancing)->exists()) {
            throw new CompensationRuleViolation('The balancing component does not exist.');
        }

        $company = filled($data['company_id'] ?? null) ? (int) $data['company_id'] : null;

        return ['effective_from' => $from, 'currency' => $currency, 'pay_frequency' => $frequency, 'company_id' => $company, 'grade_ids' => $grades ?: null, 'applicability' => $this->applicability((array) ($data['applicability'] ?? [])),
            'employee_ids' => $this->employees((array) ($data['employee_ids'] ?? []), $company, $from), 'parameters' => $this->parameters((array) ($data['parameters'] ?? [])),
            'balancing_component_id' => $balancing, 'ctc_mode' => $mode, 'change_note' => $data['change_note'] ?? null]
            // Owner, 2026-12-21: whether the company's PF and the statutory bonus are part of the CTC.
            + array_map('boolval', array_replace(SalaryStructureVersion::CTC_CHOICES, array_intersect_key($data, SalaryStructureVersion::CTC_CHOICES)));
    }

    /**
     * Narrowing by the other position dimensions (designation, level, department, division, …):
     * {position column: [ids]}, empty lists dropped, every id checked against its own catalogue.
     *
     * @return array<string, list<int>>|null
     */
    private function applicability(array $narrowing): ?array
    {
        $dimensions = SalaryStructureVersion::dimensions();
        $clean = [];
        foreach ($narrowing as $column => $ids) {
            $ids = array_values(array_unique(array_map('intval', array_filter((array) $ids))));
            if ($ids === []) {
                continue;
            }
            if ($column === 'grade_id' || ! array_key_exists($column, $dimensions)) {
                throw new CompensationRuleViolation("A structure version cannot be narrowed by [{$column}].");
            }
            sort($ids);
            $catalogue = (new EmployeePosition)->{EmployeePosition::DIMENSIONS[$column][0]}()->getRelated()->newQuery();
            if ($catalogue->whereIn('id', $ids)->count() !== count($ids)) {
                throw new CompensationRuleViolation('A '.strtolower($dimensions[$column]).' in the applicability list does not exist.');
            }
            $clean[$column] = $ids;
        }
        ksort($clean);

        return $clean ?: null;
    }

    /**
     * Employees the version names (owner, 2026-12-10): each must exist and, when the version is for one company, work
     * there (their position on the start date, or their latest one). Sorted, unique; null when none.
     *
     * @return list<int>|null
     */
    private function employees(array $ids, ?int $company, string $from): ?array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids, fn ($id) => is_numeric($id) && (int) $id > 0))));
        if ($ids === []) {
            return null;
        }
        if (count($ids) > self::MAX_NAMED) {
            throw new CompensationRuleViolation('A structure names at most '.self::MAX_NAMED.' employees; narrow it by department, grade or another dimension instead.');
        }
        sort($ids);
        $employees = Employee::query()->withoutGlobalScope(AccessScope::class)->with('person')->whereIn('id', $ids)->get()->keyBy('id');
        if ($employees->count() !== count($ids)) {
            throw new CompensationRuleViolation('An employee the structure names does not exist.');
        }
        if ($company !== null) {
            $companies = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->whereIn('employee_id', $ids)
                ->where('effective_from', '<=', $from)->orderBy('effective_from')->orderBy('id')->get(['employee_id', 'company_id'])
                ->pluck('company_id', 'employee_id');
            $later = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->whereIn('employee_id', array_diff($ids, $companies->keys()->all()))
                ->orderBy('effective_from')->orderBy('id')->get(['employee_id', 'company_id'])->pluck('company_id', 'employee_id');
            foreach ($ids as $id) {
                $at = $companies[$id] ?? $later[$id] ?? null;
                if ($at !== null && (int) $at !== $company) {
                    throw new CompensationRuleViolation($employees[$id]->auditLabel().' works in another company; this structure is for '.(Company::query()->whereKey($company)->value('name') ?? 'one company').'.');
                }
            }
        }

        return $ids;
    }

    /**
     * Structure parameters: named numbers the version's formulas use (basic_pct => 50). Names are
     * lower-cased and blank rows dropped; names are checked against the components in assertFormulas.
     *
     * @return array<string, float>|null
     */
    private function parameters(array $rows): ?array
    {
        $clean = [];
        foreach ($rows as $name => $value) {
            $name = strtolower(trim((string) $name));
            $value = is_string($value) ? trim($value) : $value;
            if ($name === '' && blank($value)) {
                continue;
            }
            if (! is_numeric($value)) {
                throw new CompensationRuleViolation("Parameter “{$name}” needs a number.");
            }
            $clean[$name] = (float) $value;
        }

        return $clean ?: null;
    }

    /** Formula mistakes (unknown names, components used before they are calculated, …) stop a draft here, not at the payroll run. */
    private function assertFormulas(SalaryStructureVersion $version): void
    {
        $errors = $this->formulas->check($version->formulaLines(), (array) ($version->parameters ?? []), $version->formulaOptions())['errors'];
        if ($errors !== []) {
            throw new CompensationRuleViolation(implode(' ', $errors));
        }
    }

    /**
     * HROne setup parity BP-2: a balancing component without a formula of its own gets the remainder formula (CTC less the
     * other CTC lines and the employer PF estimate) as this structure's override.
     */
    private function fillBalancingFormula(SalaryStructureVersion $version): void
    {
        $id = $version->balancingComponentId();
        if ($id === null || $version->formulaOptions()['ctc_mode'] !== 'ctc') {
            return;
        }
        $line = $version->components()->with('component')->where('salary_component_id', $id)->first();
        if ($line === null || $line->component === null || $line->component->formulaFor($line->formula_override) !== null || ! StructureFormulas::calculated($line->component)) {
            return;
        }
        $line->update(['formula_override' => $this->formulas->balancingFormula($version->formulaLines(), $line->component)]);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function writeComponents(SalaryStructureVersion $version, array $rows): void
    {
        $this->assertStatus($version, ['draft']);
        $seen = [];
        $clean = [];
        foreach (array_values($rows) as $i => $row) {
            $componentId = (int) ($row['salary_component_id'] ?? 0);
            $component = SalaryComponent::query()->find($componentId);
            if ($component === null) {
                throw new CompensationRuleViolation('A structure component refers to a payroll component that does not exist.');
            }
            if (isset($seen[$componentId])) {
                throw new CompensationRuleViolation("Component {$component->code} appears twice.");
            }
            $seen[$componentId] = true;
            $nature = (string) ($row['pay_nature'] ?? 'fixed');
            $frequency = (string) ($row['frequency'] ?? 'monthly');
            if (! array_key_exists($nature, config('humiq.compensation.pay_natures', [])) || ! array_key_exists($frequency, config('humiq.compensation.component_frequencies', []))) {
                throw new CompensationRuleViolation("Component {$component->code}: unknown pay nature or frequency.");
            }
            $clean[] = ['salary_structure_id' => $version->salary_structure_id, 'salary_component_id' => $componentId, 'formula_override' => filled($row['formula_override'] ?? null) ? (string) $row['formula_override'] : null, 'pay_nature' => $nature, 'frequency' => $frequency, 'sort_order' => (int) ($row['sort_order'] ?? ($i + 1) * 10)];
        }
        $version->components()->get()->each(fn (SalaryStructureComponent $c) => $c->delete());
        foreach ($clean as $row) {
            $version->components()->create($row);
        }
    }

    private function checksum(SalaryStructureVersion $version): string
    {
        // BP-2: the CTC mode and balancing component join the checksum only when set, so earlier checksums reproduce.
        // The choices of what is in the CTC (2026-12-21) join it only when they are not as before; the PF charges (2026-12-22)
        // only when over the CTC, so the checksums of 2026-12-21 reproduce too.
        $all = $version->ctcChoices();
        $choices = $all['pf_charges_in_ctc'] ? array_diff_key($all, ['pf_charges_in_ctc' => true]) : $all;
        $options = array_diff_key($version->formulaOptions(), $all);

        return hash('sha256', json_encode([
            $version->only(['salary_structure_id', 'version', 'currency', 'pay_frequency', 'company_id', 'grade_ids', 'applicability']), $version->effective_from->toDateString(),
            // Named employees (2026-12-10) join the checksum only when set, so earlier checksums reproduce.
            ...($version->employeeIds() !== [] ? [['employee_ids' => $version->employeeIds()]] : []),
            $version->components()->get()->map(fn ($c) => $c->only(['salary_component_id', 'formula_override', 'pay_nature', 'frequency', 'sort_order']))->all(),
            ...($version->parameters ? [$version->parameters] : []),
            ...($options['balancing_component_id'] !== null || $options['ctc_mode'] !== 'ctc' ? [$options] : []),
            ...($all !== SalaryStructureVersion::CTC_CHOICES ? [$choices] : []),
        ]));
    }

    /** @param  list<string>  $from */
    private function transition(SalaryStructureVersion $version, array $from, callable $step): SalaryStructureVersion
    {
        return DB::transaction(function () use ($version, $from, $step) {
            $current = SalaryStructureVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            if (! in_array($current->status, $from, true)) {
                throw new CompensationRuleViolation('This structure version is '.str_replace('_', ' ', $current->status).'; that step is not available.');
            }
            $version->setRawAttributes($current->getAttributes(), true);
            $step($version);
            $version->update(['lock_version' => (int) $current->lock_version + 1]);

            return $version;
        });
    }

    /** @param  list<string>  $statuses */
    private function assertStatus(SalaryStructureVersion $version, array $statuses): void
    {
        $status = SalaryStructureVersion::query()->whereKey($version->id)->value('status');
        if (! in_array($status, $statuses, true)) {
            throw new CompensationRuleViolation('Only a draft structure version is edited; a correction is a new version.');
        }
    }

    private function authorise(User $actor, string $permission): void
    {
        if (! $actor->hasPermission($permission)) {
            throw new CompensationRuleViolation('This needs '.PermissionName::phrase($permission).'.');
        }
    }
}
