<?php

namespace App\Domain\Compensation\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Compensation\Contracts\CompensationOutput;
use App\Domain\Compensation\Events\CompensationEvent;
use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Domain\Compensation\Support\CompensationSnapshot;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Payroll\Contracts\PayrollClosureReader;
use App\Domain\Performance\Contracts\PerformanceOutcomesReader;
use App\Domain\Workforce\Services\ChecksOrganisationScope;
use App\Domain\Workforce\Services\OrganisationDimensions;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Phase 11 bulk compensation cycles (§15): annual increment, promotion, market adjustment.
 *
 *   draft ──populate──► (lines) ──submit──► submitted ──review──► under_review ──approve──► approved ──execute──► executed
 *              ▲                                 │                    │
 *              └─────────── return ──────────────┴────────────────────┘          reject / cancel
 *
 * Each line is an ordinary CompensationChange (source "cycle"), so every employee-level step is the
 * same controlled, audited path as a single change. Populating snapshots the eligible employees and
 * their compensation in force on the cycle date and proposes each new CTC deterministically:
 * previous × (1 + percent / 100), the percent coming from the cycle's default or, when a performance
 * cycle is named, from the employee's finalized rating label (PerformanceOutcomesReader). A rating never
 * decides anything by itself: every line is reviewed, approved and executed by people.
 *
 * HROne parity PO-17 (increment calculator, IncrementCalculator): the population can be narrowed by organisation
 * filters and pasted codes, values can be a percent of fixed pay or an amount, a CTC band × rating grid can replace the
 * rating matrix (whose earlier shape is read as before) and increments can be prorated by tenure. Populating records
 * every employee it skipped and why (the error file), including a line a compensation rule refuses — the other lines
 * are still proposed. A cycle can be cloned as the starting point of a new one; sharing it with managers and their
 * proposals is IncrementPlanSharing.
 *
 * Preparer, reviewer, approver and executor are four different people — or, when the organisation asks for two
 * (CompensationDuties, owner 2026-12-07), the preparer and one other person who takes the other steps. Execution runs under one audit
 * operation id in one transaction (all lines or none) and is idempotent: executing an executed cycle
 * returns the same operation id and changes nothing.
 */
final class CompensationCycles
{
    use ChecksOrganisationScope;

    public function __construct(
        private readonly CompensationChanges $changes,
        private readonly OrganisationDimensions $dimensions,
        private readonly AccessScopes $scopes,
        private readonly PerformanceOutcomesReader $performance,
        private readonly AuditRecorder $audit,
        private readonly CompensationOutput $output,
        private readonly IncrementCalculator $calculator,
        private readonly IncrementPlanSharing $sharing,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $actor): CompensationCycle
    {
        if (($data['cycle_type'] ?? null) === CompensationCycle::UPLOAD) {
            throw new CompensationRuleViolation('A salary upload cycle is prepared from a file (Compensation › Salary uploads).');
        }

        return $this->open($data, $actor);
    }

    /**
     * A "salary upload" cycle whose lines are the proposals a salary file gave (SalaryImports, the compensation sheets of
     * Data import: CompensationRowImports), one per employee, source "import". Lines a rule refuses are reported, not
     * added; a cycle that gets no line is cancelled. It is never populated.
     *
     * Owner, 2026-12-10: the uploader's run is their submission, so the cycle is sent for review here, for every kind of
     * upload alike (the workbook's Salaries sheet used to stay a draft nobody else could see). From here it is an ordinary
     * cycle: reviewed, approved and executed by the people CompensationDuties allows, every line or none. Should sending it
     * fail, it stays a draft the uploader sends from the upload or the cycle (CycleProgress says so).
     *
     * @param  array<string, mixed>  $data  code, name, company_id, effective_from
     * @param  array<int|string, array{0: Employee, 1: array<string, mixed>}>  $lines  key => [employee, proposal]
     * @return array{cycle: CompensationCycle, lines: array<int|string, CompensationChange|string>} per key: the line, or why it was refused
     */
    public function fromUpload(array $data, array $lines, User $actor): array
    {
        $this->authorise($actor, 'compensation.propose');

        return DB::transaction(function () use ($data, $lines, $actor) {
            $cycle = $this->open(['cycle_type' => CompensationCycle::UPLOAD, 'default_increase_percent' => 0] + $data, $actor);
            $results = [];
            $snapshot = [];
            foreach ($lines as $key => [$employee, $proposal]) {
                try {
                    $results[$key] = DB::transaction(function () use ($cycle, $employee, $proposal, $actor) {
                        $change = $this->changes->propose($employee, $proposal, $actor, 'import');
                        $change->update(['compensation_cycle_id' => $cycle->id]);

                        return $change;
                    });
                    $snapshot[] = $employee->id.':'.$results[$key]->ctc_annual;
                } catch (CompensationRuleViolation $e) {
                    $results[$key] = $e->getMessage();
                }
            }

            if ($snapshot === []) {
                $this->cancel($cycle, $actor, 'No line of the salary upload could be proposed.');

                return ['cycle' => $cycle->refresh(), 'lines' => $results];
            }
            sort($snapshot);
            $cycle->update(['employee_count' => count($snapshot), 'snapshot_checksum' => hash('sha256', implode('|', $snapshot)), 'populated_at' => now(), 'lock_version' => $cycle->lock_version + 1]);
            $this->audit->record(AuditAction::StatusChange, 'compensation', $cycle, [], null, actor: $actor, effectiveDate: $cycle->effective_from, metadata: ['event' => 'uploaded', 'lines' => count($snapshot), 'refused' => count($lines) - count($snapshot)]);

            $this->sendForReview($cycle, $actor);

            return ['cycle' => $cycle->refresh(), 'lines' => $results];
        });
    }

    /**
     * HROne parity PO-17 "Clone": a new draft cycle with the rules of $source (type, company and unit, budget,
     * performance cycle, default, matrix or grid, basis, proration, population), under the new code and name in $data;
     * any rule given in $data replaces the copied one. No line, share or proposal is copied.
     *
     * @param  array<string, mixed>  $data
     */
    public function clone(CompensationCycle $source, array $data, User $actor): CompensationCycle
    {
        $this->authorise($actor, 'compensation.cycles');
        $this->assertRecordInScope($actor, $source);
        if ($source->isUpload()) {
            throw new CompensationRuleViolation('A salary upload cycle is not cloned; upload a new file instead.');
        }
        $copied = [];
        foreach (['cycle_type', 'company_id', 'organisation_node_id', 'location_id', 'effective_from', 'compensation_budget_id', 'performance_cycle_id', 'default_increase_percent', 'rating_increase_percent', 'population', 'increment_basis', 'default_increase_amount', 'prorate_on_tenure', 'proration_basis', 'proration_cutoff', 'proration_full_months'] as $rule) {
            $value = $source->getAttribute($rule);
            $copied[$rule] = $value instanceof CarbonInterface ? $value->toDateString() : $value;
        }

        return DB::transaction(function () use ($source, $data, $copied, $actor) {
            $cycle = $this->open(['cloned_from_id' => $source->id] + $data + $copied, $actor);
            $this->audit->record(AuditAction::StatusChange, 'compensation', $cycle, [], null, actor: $actor, effectiveDate: $cycle->effective_from, metadata: ['event' => 'cloned', 'cloned_from' => $source->code]);

            return $cycle;
        });
    }

    /**
     * The cycle a create would write, validated, without writing it (the increment calculator's preview).
     *
     * @param  array<string, mixed>  $data
     */
    public function draftOf(array $data, User $actor): CompensationCycle
    {
        return (new CompensationCycle)->forceFill($this->attributes($data, $actor) + ['status' => 'draft']);
    }

    /**
     * HROne parity PO-17: what populating a cycle would give, without writing anything — the planned lines and the
     * employees it would skip. Compensation rules checked only when a line is proposed (structure, lifecycle) are not
     * run here.
     *
     * @return array{lines: list<array{employee: Employee, current: CompensationSnapshot, result: array<string, mixed>}>, errors: list<array{employee_id: ?int, employee_code: ?string, reason: string}>, excluded: list<array{column: string, reason: string, count: int}>}
     */
    public function plan(CompensationCycle $cycle, User $actor): array
    {
        $this->authorise($actor, 'compensation.cycles');
        $employees = $this->eligible($cycle, $actor);
        $inForce = $this->output->inForceOn($employees->keys()->all(), $cycle->effective_from->copy());
        $errors = $this->calculator->missingCodes($cycle, $employees);
        $lines = [];
        $error = fn (Employee $e, string $reason) => ['employee_id' => (int) $e->id, 'employee_code' => (string) $e->employee_code, 'reason' => $reason];
        foreach ($employees as $employee) {
            $current = $inForce[(int) $employee->id] ?? null;
            if ($current === null) {
                $errors[] = $error($employee, 'No approved compensation in force on the effective date.');

                continue;
            }
            if ((int) $employee->user_id === (int) $actor->id) {
                $errors[] = $error($employee, 'Your own compensation: no one plans their own increment.');

                continue;
            }
            $result = $this->calculator->evaluate($cycle, $employee, $current, $this->outcomeFor($cycle, $employee));
            if ($result['skip'] !== null) {
                $errors[] = $error($employee, $result['skip']);

                continue;
            }
            $lines[] = ['employee' => $employee, 'current' => $current, 'result' => $result];
        }

        return ['lines' => $lines, 'errors' => $errors, 'excluded' => $this->excluded($cycle, $actor)];
    }

    /**
     * Master relationships R2: the people a cycle's filters leave out only because their position has no value there
     * ("12 employees excluded: no department"), counted per filter, so the preview explains who is missing and why.
     * People with another value are not counted: they are outside the filter, not missing data.
     *
     * @return list<array{column: string, reason: string, count: int}>
     */
    public function excluded(CompensationCycle $cycle, User $actor): array
    {
        // The cycle's filters: column => the ids it keeps (a cycle column and the population's organisation lists).
        $filters = [];
        foreach (['location_id', 'business_unit_id', 'division_id', 'department_id', 'team_id'] as $column) {
            if (filled($cycle->getAttribute($column))) {
                $filters[$column][] = (int) $cycle->getAttribute($column);
            }
        }
        foreach ((array) (($cycle->population ?? [])['organisation'] ?? []) as $column => $ids) {
            if (in_array($column, IncrementCalculator::POPULATION_COLUMNS, true) && (array) $ids !== []) {
                $filters[$column] = [...($filters[$column] ?? []), ...array_map('intval', (array) $ids)];
            }
        }
        $out = [];
        foreach ($filters as $column => $ids) {
            // Left out only because this value is missing: every other filter matches (or is missing too).
            $count = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->effectiveOn($cycle->effective_from->toDateString())
                ->where('company_id', $cycle->company_id)->whereNull($column)
                ->where(function ($q) use ($filters, $column) {
                    foreach ($filters as $other => $keep) {
                        if ($other !== $column) {
                            $q->where(fn ($w) => $w->whereIn($other, $keep)->orWhereNull($other));
                        }
                    }
                })
                ->whereHas('employee', fn ($q) => $q->withoutGlobalScope(AccessScope::class)->whereIn('lifecycle_state', config('humiq.compensation.lifecycle.cycles', []))
                    ->when($this->scopes->isScoped($actor), fn ($q) => $q->whereIn('id', $this->scopes->employeeKeys($actor))))
                ->distinct()->count('employee_id');
            if ($count > 0) {
                $out[] = ['column' => $column, 'reason' => 'no '.strtolower(EmployeePosition::DIMENSIONS[$column][1]), 'count' => $count];
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $data */
    private function open(array $data, User $actor): CompensationCycle
    {
        return CompensationCycle::query()->create($this->attributes($data, $actor));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> the new cycle's columns
     */
    private function attributes(array $data, User $actor): array
    {
        $this->authorise($actor, 'compensation.cycles');
        foreach (['code', 'name', 'cycle_type', 'company_id', 'effective_from'] as $field) {
            if (blank($data[$field] ?? null)) {
                throw new CompensationRuleViolation("A compensation cycle needs {$field}.");
            }
        }
        if (! array_key_exists($data['cycle_type'], config('humiq.compensation.cycle_types', []))) {
            throw new CompensationRuleViolation("Unknown cycle type [{$data['cycle_type']}].");
        }
        if (CompensationCycle::query()->withoutGlobalScope(AccessScope::class)->where('code', strtoupper(trim((string) $data['code'])))->exists()) {
            throw new CompensationRuleViolation('A compensation cycle with the code '.strtoupper(trim((string) $data['code'])).' already exists.');
        }
        $node = $this->dimensions->forNode(filled($data['organisation_node_id'] ?? null) ? (int) $data['organisation_node_id'] : null);
        if ($node['company_id'] && (int) $node['company_id'] !== (int) $data['company_id']) {
            throw new CompensationRuleViolation('A cycle covers one company and its organisation units.');
        }
        $this->assertDimensionsInScope($actor, ['company_id' => (int) $data['company_id'], 'location_id' => $data['location_id'] ?? null, ...array_intersect_key($node, array_flip(OrganisationDimensions::UNIT_COLUMNS))]);
        $percent = $data['default_increase_percent'] ?? 0;
        if (! is_numeric($percent) || (float) $percent < -100 || (float) $percent > 1000) {
            throw new CompensationRuleViolation('The default increase must be a percentage between -100 and 1000.');
        }
        // The rating matrix (earlier shape, same checks) or the CTC band × rating grid, the basis, proration and population.
        $rules = $this->calculator->rules($data);
        if (filled($data['cloned_from_id'] ?? null) && ! CompensationCycle::query()->whereKey($data['cloned_from_id'])->exists()) {
            throw new CompensationRuleViolation('The cycle cloned from does not exist.');
        }

        return [
            'code' => strtoupper(trim((string) $data['code'])), 'name' => $data['name'], 'cycle_type' => $data['cycle_type'],
            'company_id' => (int) $data['company_id'], 'organisation_node_id' => $data['organisation_node_id'] ?? null, 'location_id' => $data['location_id'] ?? null,
            ...array_intersect_key($node, array_flip(OrganisationDimensions::UNIT_COLUMNS)),
            'effective_from' => Carbon::parse($data['effective_from'])->toDateString(), 'compensation_budget_id' => $data['compensation_budget_id'] ?? null,
            'performance_cycle_id' => $data['performance_cycle_id'] ?? null, 'default_increase_percent' => round((float) $percent, 2),
            'prepared_by' => $actor->id, 'cloned_from_id' => filled($data['cloned_from_id'] ?? null) ? (int) $data['cloned_from_id'] : null,
            ...$rules,
        ];
    }

    /**
     * Snapshot the eligible employees and propose one line each (replacing earlier draft lines).
     *
     * @return array{lines: int, skipped: int}
     */
    public function populate(CompensationCycle $cycle, User $actor): array
    {
        $this->authorise($actor, 'compensation.cycles');
        $this->authorise($actor, 'compensation.propose');
        if ((int) $cycle->prepared_by !== (int) $actor->id) {
            throw new CompensationRuleViolation('Only the preparer populates a compensation cycle.');
        }

        return DB::transaction(function () use ($cycle, $actor) {
            $current = $this->lock($cycle, ['draft']);
            if ($current->isUpload()) {
                throw new CompensationRuleViolation('A salary upload cycle takes its lines from its file; it is not populated.');
            }
            $this->assertRecordInScope($actor, $current);
            $cycle->setRawAttributes($current->getAttributes(), true);
            // HROne parity PO-17: managers' proposals still open lapse, the lines they were made on are replaced.
            $this->sharing->lapse($cycle, 'The plan was calculated again.', detach: true);
            CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)->get()->each(fn (CompensationChange $c) => $c->delete());

            $date = $cycle->effective_from->copy();
            $plan = $this->plan($cycle, $actor);
            $errors = $plan['errors'];
            $lines = 0;
            $snapshot = [];
            foreach ($plan['lines'] as ['employee' => $employee, 'current' => $row, 'result' => $result]) {
                $proposed = $result['proposed'];
                try {
                    // A line a compensation rule refuses is skipped and reported; the other lines are still proposed.
                    DB::transaction(function () use ($cycle, $employee, $row, $result, $proposed, $date, $actor) {
                        $change = $this->changes->propose($employee, [
                            'change_type' => config("humiq.compensation.cycle_types.{$cycle->cycle_type}.change_type", 'annual_increment'),
                            'effective_from' => $date->toDateString(), 'salary_structure_id' => $row->structureId, 'ctc_annual' => $proposed,
                            'currency' => $row->currency, 'pay_frequency' => $row->payFrequency, 'component_values' => $row->componentValues,
                            'variable_target_annual' => $row->variableTargetAnnual,
                            'reason' => "{$cycle->name}: ".$this->calculator->reasonFor($cycle, $result, $row->currency).$this->suggestion($cycle, $employee),
                        ], $actor, 'cycle');
                        $change->update(['compensation_cycle_id' => $cycle->id, 'compensation_budget_id' => $cycle->compensation_budget_id, 'performance_label' => $result['label'], 'increase_percent' => $result['percent'], 'base_ctc_annual' => $row->ctcAnnual]);
                    });
                } catch (CompensationRuleViolation $e) {
                    $errors[] = ['employee_id' => (int) $employee->id, 'employee_code' => (string) $employee->employee_code, 'reason' => $e->getMessage()];

                    continue;
                }
                $snapshot[] = $employee->id.':'.$row->assignmentId.':'.$proposed;
                $lines++;
            }
            $skipped = count($errors);
            sort($snapshot);
            $cycle->update(['employee_count' => $lines, 'snapshot_checksum' => hash('sha256', implode('|', $snapshot)), 'population_errors' => $errors ?: null, 'populated_at' => now(), 'lock_version' => $cycle->lock_version + 1]);
            $this->audit->record(AuditAction::StatusChange, 'compensation', $cycle, [], null, actor: $actor, effectiveDate: $date, metadata: ['event' => 'populated', 'lines' => $lines, 'skipped' => $skipped]);

            return ['lines' => $lines, 'skipped' => $skipped];
        });
    }

    /**
     * Owner, 2026-12-10: send an upload's cycle for review, and when it cannot go, keep the reason on its record, so
     * the upload, the cycle and the uploader's My work say why it is still a draft (CycleProgress::timeline). Returns
     * null when sent, else the reason. A database refusal is logged and never shown (it names the server and SQL).
     */
    public function sendForReview(CompensationCycle $cycle, User $actor): ?string
    {
        try {
            $this->submit($cycle, $actor);

            return null;
        } catch (CompensationRuleViolation|RuntimeException $e) {
            report($e);
            $reason = $e instanceof QueryException ? 'The database refused it; the error has been logged for your administrator.' : $e->getMessage();
            rescue(fn () => $this->audit->record(AuditAction::StatusChange, 'compensation', $cycle->refresh(), [], $reason, actor: $actor,
                effectiveDate: $cycle->effective_from, metadata: ['event' => 'not_sent', 'cycle' => $cycle->code]), report: true);

            return $reason;
        }
    }

    public function submit(CompensationCycle $cycle, User $actor): CompensationCycle
    {
        if ((int) $cycle->prepared_by !== (int) $actor->id) {
            throw new CompensationRuleViolation('Only the preparer submits a compensation cycle.');
        }

        return $this->step($cycle, ['draft'], 'submitted', $actor, AuditAction::Submitted, function (CompensationCycle $cycle) use ($actor) {
            $lines = $this->lines($cycle, ['draft']);
            if ($lines->isEmpty()) {
                throw new CompensationRuleViolation('Populate the cycle before submitting it.');
            }
            $this->changes->quietly(fn () => $lines->each(fn (CompensationChange $c) => $this->changes->submit($c, $actor)));
            $this->sharing->lapse($cycle, 'The plan was submitted for review.');
            $cycle->update(['submitted_at' => now()]);

            return $this->holders('compensation.review', [$cycle->prepared_by]);
        });
    }

    public function review(CompensationCycle $cycle, User $actor): CompensationCycle
    {
        $this->authorise($actor, 'compensation.review');
        $this->assertNotActor($cycle, $actor, ['prepared_by'], 'review');

        return $this->step($cycle, ['submitted'], 'under_review', $actor, AuditAction::Reviewed, function (CompensationCycle $cycle) use ($actor) {
            $this->changes->quietly(fn () => $this->lines($cycle, ['submitted'])->each(fn (CompensationChange $c) => $this->changes->review($c, $actor)));
            $cycle->update(['reviewed_by' => $actor->id, 'reviewed_at' => now()]);

            return $this->holders('compensation.approve', CompensationDuties::except($cycle->prepared_by, [$actor->id]));
        });
    }

    public function approve(CompensationCycle $cycle, User $actor): CompensationCycle
    {
        $this->authorise($actor, 'compensation.approve');
        $this->assertNotActor($cycle, $actor, ['prepared_by', 'reviewed_by'], 'approve');

        return $this->step($cycle, ['under_review'], 'approved', $actor, AuditAction::Approved, function (CompensationCycle $cycle) use ($actor) {
            $this->assertNotActor($cycle, $actor, ['prepared_by', 'reviewed_by'], 'approve');
            $this->changes->quietly(fn () => $this->lines($cycle, ['under_review'])->each(fn (CompensationChange $c) => $this->changes->approve($c, $actor)));
            $cycle->update(['approved_by' => $actor->id, 'approved_at' => now()]);
            CompensationEvent::dispatch('compensation.cycle.approved', null, $cycle, ['cycle' => $cycle->code, 'lines' => $cycle->employee_count, 'effective_date' => $cycle->effective_from->toDateString()], array_filter([(int) $cycle->prepared_by]));

            return $this->holders('compensation.execute', CompensationDuties::except($cycle->prepared_by, [$cycle->reviewed_by, $actor->id]));
        });
    }

    public function reject(CompensationCycle $cycle, User $actor, string $note): CompensationCycle
    {
        $this->authoriseAny($actor, ['compensation.review', 'compensation.approve']);
        $this->assertNotActor($cycle, $actor, ['prepared_by'], 'reject');
        if (trim($note) === '') {
            throw new CompensationRuleViolation('Rejecting a cycle needs a reason.');
        }

        return $this->step($cycle, ['submitted', 'under_review'], 'rejected', $actor, AuditAction::Rejected, function (CompensationCycle $cycle) use ($actor, $note) {
            $this->changes->quietly(fn () => $this->lines($cycle, CompensationChange::PENDING)->each(fn (CompensationChange $c) => $this->changes->reject($c, $actor, $note)));
            $cycle->update(['decision_note' => $note]);

            return [(int) $cycle->prepared_by];
        });
    }

    /**
     * Owner, 2026-12-08 ("approve all except one"): reject some employees of a cycle under review while the rest go on.
     * Each chosen line is rejected through CompensationChanges like any other change (its own audit record); the cycle
     * keeps its other lines and its status. Choosing every open line rejects the cycle itself.
     *
     * @param  list<int|string>  $lineIds
     * @return int how many employees were rejected
     */
    public function leaveOut(CompensationCycle $cycle, User $actor, array $lineIds, string $note): int
    {
        $this->authoriseAny($actor, ['compensation.review', 'compensation.approve']);
        $this->assertNotActor($cycle, $actor, ['prepared_by'], 'reject');
        if (trim($note) === '') {
            throw new CompensationRuleViolation('Rejecting employees of a cycle needs a reason.');
        }
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        if ($lineIds === []) {
            throw new CompensationRuleViolation('Choose at least one employee.');
        }

        return DB::transaction(function () use ($cycle, $actor, $lineIds, $note) {
            $current = $this->lock($cycle, ['submitted', 'under_review']);
            $this->assertRecordInScope($actor, $current);
            $cycle->setRawAttributes($current->getAttributes(), true);
            $open = $this->lines($cycle, ['submitted', 'under_review']);
            $chosen = $open->whereIn('id', $lineIds)->values();
            if ($chosen->count() !== count($lineIds)) {
                throw new CompensationRuleViolation('Some of the chosen employees are no longer waiting in this cycle. Refresh and choose again.');
            }
            if ($chosen->count() === $open->count()) {
                $this->reject($cycle, $actor, $note);

                return $chosen->count();
            }
            $this->changes->quietly(fn () => $chosen->each(fn (CompensationChange $c) => $this->changes->reject($c, $actor, $note)));
            $cycle->update(['lock_version' => (int) $current->lock_version + 1]);
            $this->audit->record(AuditAction::Rejected, 'compensation', $cycle, [['field' => 'lines', 'before' => $open->count(), 'after' => $open->count() - $chosen->count()]], $note,
                actor: $actor, effectiveDate: $cycle->effective_from, metadata: ['cycle' => $cycle->code, 'rejected_lines' => $chosen->pluck('id')->all()]);
            CompensationEvent::dispatch('compensation.cycle.lines_rejected', null, $cycle, ['cycle' => $cycle->code, 'lines' => $chosen->count()], array_filter([(int) $cycle->prepared_by]));

            return $chosen->count();
        });
    }

    public function cancel(CompensationCycle $cycle, User $actor, string $reason): CompensationCycle
    {
        if (trim($reason) === '') {
            throw new CompensationRuleViolation('Cancelling a cycle needs a reason.');
        }
        $isPreparer = (int) $cycle->prepared_by === (int) $actor->id;
        if (! $isPreparer && ! $actor->hasPermission('compensation.approve')) {
            throw new CompensationRuleViolation(('This needs '.PermissionName::phrase('compensation.approve').' (or being the preparer).'));
        }

        return $this->step($cycle, ['draft', 'submitted', 'under_review', 'approved'], 'cancelled', $actor, AuditAction::Cancelled, function (CompensationCycle $cycle) use ($actor, $reason, $isPreparer) {
            if ($cycle->getRawOriginal('status') === 'approved' && $isPreparer) {
                throw new CompensationRuleViolation('An approved cycle is cancelled only by an approver who did not prepare it.');
            }
            $this->changes->quietly(fn () => $this->lines($cycle, ['draft', 'submitted', 'under_review', 'approved'])->each(fn (CompensationChange $c) => $this->changes->cancel($c, $actor, 'Cycle '.$cycle->code.' cancelled: '.$reason)));
            $cycle->update(['closed_by' => $actor->id, 'closed_at' => now(), 'decision_note' => $reason]);

            return [(int) $cycle->prepared_by];
        });
    }

    /**
     * The closed payroll months executing the cycle reaches, to ask about arrears: the line that reaches furthest back.
     *
     * @return array{months: string, payout: string}|null
     */
    public function arrearsReach(CompensationCycle $cycle): ?array
    {
        $closed = app(PayrollClosureReader::class)->latestClosedPeriodEnd();
        if ($closed === null) {
            return null;
        }
        $lines = CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)
            ->whereIn('status', ['submitted', 'under_review', 'approved'])->whereDate('effective_from', '<=', $closed->toDateString())
            ->orderBy('effective_from')->orderBy('id')->get(['id', 'employee_id', 'effective_from']);
        foreach ($lines as $line) {
            if (($reach = $this->changes->arrearsReach($line)) !== null) {
                return $reach;
            }
        }

        return null;
    }

    /**
     * Execute every approved line under one operation id, in one transaction: either every line enters
     * the compensation timeline or none does. Idempotent: an executed cycle returns its operation id. $arrears answers
     * for every line that reaches a closed payroll month (CompensationChanges::schedule refuses one without an answer).
     */
    public function execute(CompensationCycle $cycle, User $actor, ?bool $arrears = null): string
    {
        $this->authorise($actor, 'compensation.execute');
        $this->assertNotActor($cycle, $actor, ['prepared_by', 'reviewed_by', 'approved_by'], 'execute');

        return DB::transaction(function () use ($cycle, $actor, $arrears) {
            $current = CompensationCycle::query()->withoutGlobalScope(AccessScope::class)->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            if ($current->status === 'executed') {
                $cycle->setRawAttributes($current->getAttributes(), true);

                return (string) $current->operation_id;   // already done: nothing changes
            }
            if ($current->status !== 'approved') {
                throw new CompensationRuleViolation('This cycle is '.str_replace('_', ' ', $current->status).'; only an approved cycle is executed.');
            }
            $this->assertRecordInScope($actor, $current);
            $cycle->setRawAttributes($current->getAttributes(), true);
            $this->assertNotActor($cycle, $actor, ['prepared_by', 'reviewed_by', 'approved_by'], 'execute');
            $lines = $this->lines($cycle, ['approved']);

            $operationId = $this->audit->operation('compensation', "Execute compensation cycle {$cycle->code}", function () use ($lines, $actor, $arrears) {
                $this->changes->quietly(fn () => $lines->each(fn (CompensationChange $c) => $this->changes->schedule($c, $actor, $arrears)));

                return ['succeeded' => $lines->count(), 'ids' => $lines->pluck('id')->all()];
            }, entityType: CompensationChange::class);

            $cycle->update(['status' => 'executed', 'executed_by' => $actor->id, 'executed_at' => now(), 'operation_id' => $operationId, 'lock_version' => $current->lock_version + 1]);
            $this->audit->record(AuditAction::Scheduled, 'compensation', $cycle, [['field' => 'status', 'before' => 'approved', 'after' => 'executed']], null, actor: $actor, effectiveDate: $cycle->effective_from, metadata: ['operation_id' => $operationId, 'lines' => $lines->count()]);
            CompensationEvent::dispatch('compensation.cycle.executed', null, $cycle, ['cycle' => $cycle->code, 'lines' => $lines->count(), 'effective_date' => $cycle->effective_from->toDateString()], array_values(array_unique(array_filter([(int) $cycle->prepared_by, (int) $cycle->approved_by]))));

            return $operationId;
        });
    }

    /** @return Collection<int, Employee> keyed by id */
    private function eligible(CompensationCycle $cycle, User $actor)
    {
        $date = $cycle->effective_from->toDateString();
        $positions = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->select('employee_id')->effectiveOn($date)->where('company_id', $cycle->company_id)
            ->when($cycle->location_id, fn ($q, $id) => $q->where('location_id', $id));
        foreach (OrganisationDimensions::UNIT_COLUMNS as $column) {
            if (in_array($column, ['business_unit_id', 'division_id', 'department_id', 'team_id'], true)) {
                $positions->when($cycle->getAttribute($column), fn ($q, $id) => $q->where($column, $id));
            }
        }
        $employees = Employee::query()->withoutGlobalScope(AccessScope::class);
        // HROne parity PO-17: the population's organisation filters and pasted codes (none = as before).
        $this->calculator->applyPopulation($cycle, $positions, $employees);

        return $employees->whereIn('id', $positions)
            ->whereIn('lifecycle_state', config('humiq.compensation.lifecycle.cycles', []))
            ->when($this->scopes->isScoped($actor), fn ($q) => $q->whereIn('id', $this->scopes->employeeKeys($actor)))
            ->orderBy('id')->get()->keyBy('id');
    }

    /**
     * HROne setup parity HP-8i: the increment the appraisal's reviewers recommended (performance policy), read through the
     * performance contract and shown on the line as a suggestion only — it never changes the proposed amount.
     */
    private function suggestion(CompensationCycle $cycle, Employee $employee): string
    {
        if (! $cycle->performance_cycle_id) {
            return '';
        }
        $increment = $this->performance->finalOutcome((int) $employee->id, (int) $cycle->performance_cycle_id)['recommendations']['increment'] ?? null;
        if (! is_array($increment) || ! is_numeric($increment['value'] ?? null)) {
            return '';
        }
        $value = rtrim(rtrim(number_format((float) $increment['value'], 2, '.', ''), '0'), '.');

        return ' (appraisal suggests '.(($increment['type'] ?? 'percentage') === 'amount' ? $value.' as an amount' : $value.'%').')';
    }

    /**
     * The finalized performance outcome the rules read (PerformanceOutcomesReader), when the cycle names a performance
     * cycle and has a rating matrix or a grid; the value then comes from IncrementCalculator::evaluate().
     *
     * @return array<string, mixed>|null
     */
    private function outcomeFor(CompensationCycle $cycle, Employee $employee): ?array
    {
        if (! $cycle->performance_cycle_id || ((array) ($cycle->rating_increase_percent ?? [])) === []) {
            return null;
        }

        return $this->performance->finalOutcome((int) $employee->id, (int) $cycle->performance_cycle_id);
    }

    /**
     * @param  list<string>  $from
     * @param  callable(CompensationCycle): list<int>  $work  returns the users to notify
     */
    private function step(CompensationCycle $cycle, array $from, string $to, User $actor, AuditAction $action, callable $work): CompensationCycle
    {
        return DB::transaction(function () use ($cycle, $from, $to, $actor, $action, $work) {
            $current = $this->lock($cycle, $from);
            $this->assertRecordInScope($actor, $current);
            $cycle->setRawAttributes($current->getAttributes(), true);
            $before = $current->status;
            $recipients = $work($cycle);
            $cycle->update(['status' => $to, 'lock_version' => (int) $current->lock_version + 1]);
            $this->audit->record($action, 'compensation', $cycle, [['field' => 'status', 'before' => $before, 'after' => $to]], null, actor: $actor, effectiveDate: $cycle->effective_from, metadata: ['cycle' => $cycle->code, 'lines' => $cycle->employee_count]);
            CompensationEvent::dispatch('compensation.cycle.'.$to, null, $cycle, ['cycle' => $cycle->code, 'lines' => $cycle->employee_count, 'status' => $to], array_values(array_unique(array_filter($recipients))));

            return $cycle;
        });
    }

    /** @param  list<string>  $statuses */
    private function lock(CompensationCycle $cycle, array $statuses): CompensationCycle
    {
        $current = CompensationCycle::query()->withoutGlobalScope(AccessScope::class)->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
        if (! in_array($current->status, $statuses, true)) {
            throw new CompensationRuleViolation('This cycle is '.str_replace('_', ' ', $current->status).'; that step is not available.');
        }

        return $current;
    }

    /** @param  list<string>  $statuses */
    private function lines(CompensationCycle $cycle, array $statuses)
    {
        return CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)->whereIn('status', $statuses)->orderBy('id')->get();
    }

    /** @param  list<string>  $columns */
    private function assertNotActor(CompensationCycle $cycle, User $actor, array $columns, string $step): void
    {
        // Owner, 2026-12-07: with two people (compensation.approval_people) only the preparer is kept apart.
        foreach (CompensationDuties::apart($columns) as $column) {
            if ($cycle->getAttribute($column) !== null && (int) $cycle->getAttribute($column) === (int) $actor->id) {
                throw new CompensationRuleViolation('The '.str_replace(['prepared_by', 'reviewed_by', 'approved_by'], ['preparer', 'reviewer', 'approver'], $column)." of a compensation cycle cannot {$step} it.");
            }
        }
    }

    /** @return list<int> */
    private function holders(string $permission, array $except): array
    {
        $except = array_map('intval', array_filter($except));

        return User::query()->forCurrentTenant()->get()->filter(fn (User $u) => $u->isActive() && ! in_array((int) $u->id, $except, true) && $u->hasPermission($permission))->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    private function authorise(User $actor, string $permission): void
    {
        if (! $actor->hasPermission($permission)) {
            throw new CompensationRuleViolation('This needs '.PermissionName::phrase($permission).'.');
        }
    }

    /** @param  list<string>  $permissions */
    private function authoriseAny(User $actor, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if ($actor->hasPermission($permission)) {
                return;
            }
        }
        throw new CompensationRuleViolation('This needs '.PermissionName::anyOf($permissions).'.');
    }
}
