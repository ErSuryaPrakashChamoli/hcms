<?php

namespace App\Domain\Compensation\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\User;
use App\Domain\Organisation\Models\Company;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Support\EffectiveDating\HasEffectiveDates;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 11: one effective-dated version of a compensation structure — which payroll components it is
 * built from, in which order, with which overrides, for which companies / grades / other position
 * dimensions, in which currency.
 *
 * Draft → pending approval → scheduled (approved, later date) / active (in force) → superseded, or
 * archived. Only a draft is edited; from submission the content is frozen, and once approved only the
 * end date (closed once, when the next version is approved) and the status move. A correction is a new
 * version from a later date.
 */
#[Fillable(['tenant_id', 'salary_structure_id', 'version', 'status', 'effective_from', 'effective_to', 'currency', 'pay_frequency', 'company_id', 'grade_ids', 'applicability', 'employee_ids', 'parameters', 'balancing_component_id', 'ctc_mode', 'pf_in_ctc', 'bonus_in_ctc', 'pf_charges_in_ctc', 'change_note', 'checksum', 'prepared_by', 'submitted_at', 'approved_by', 'approved_at', 'decision_note', 'archived_at', 'lock_version'])]
class SalaryStructureVersion extends Model
{
    use Auditable, BelongsToTenant, HasEffectiveDates;

    public const STATUSES = ['draft' => 'Draft', 'pending_approval' => 'Pending approval', 'scheduled' => 'Approved — scheduled', 'active' => 'Active', 'superseded' => 'Superseded', 'archived' => 'Archived'];

    /** Approved versions: part of the structure's effective-dated history. */
    public const APPROVED = ['scheduled', 'active', 'superseded'];

    public const CONTENT = ['salary_structure_id', 'version', 'effective_from', 'currency', 'pay_frequency', 'company_id', 'grade_ids', 'applicability', 'employee_ids', 'parameters', 'balancing_component_id', 'ctc_mode', 'pf_in_ctc', 'bonus_in_ctc', 'pf_charges_in_ctc', 'change_note'];

    /** HROne setup parity BP-2: built from CTC (balanced to it, as before) or from component amounts (CTC worked out from them). */
    /** The "narrow by" choice for named employees in a form (kept in employee_ids, not in a position column). */
    public const EMPLOYEES = 'employee_id';

    /** mismatch() for a version that covers only the employees it names, and not this one. */
    public const NAMED_ONLY = 'named employees';

    public const CTC_MODES = ['ctc' => 'From CTC (components add up to the CTC)', 'components' => 'From component amounts (CTC is worked out)'];

    /**
     * Owner, 2026-12-21: what the structure chooses to have in the CTC or over it, as every version before the choice has it.
     * Owner, 2026-12-22: the PF administration and EDLI charges too, where the company's PF is part of the CTC (over it, they
     * go with it). Keep the order: CompensationSegment takes them in it.
     */
    public const CTC_CHOICES = ['pf_in_ctc' => true, 'bonus_in_ctc' => false, 'pf_charges_in_ctc' => true];

    protected $attributes = ['status' => 'draft', 'currency' => 'INR', 'pay_frequency' => 'monthly', 'ctc_mode' => 'ctc', 'lock_version' => 0] + self::CTC_CHOICES;

    /** Owner, 2026-12-23: only while CompensationStructures::restartFrom corrects the dates (correctingDates). */
    private static bool $correctingDates = false;

    /**
     * Run a correction of approved versions' dates: the start of one moved, an earlier one closed again. Nothing else of
     * an approved version changes in it.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function correctingDates(callable $callback): mixed
    {
        self::$correctingDates = true;
        try {
            return $callback();
        } finally {
            self::$correctingDates = false;
        }
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            $was = $version->getRawOriginal('status');
            $content = array_values(array_diff(array_intersect(array_keys($version->getDirty()), self::CONTENT), self::$correctingDates ? ['effective_from'] : []));
            if ($content !== [] && $was !== 'draft') {
                throw new CompensationRuleViolation('Only a draft structure version is edited; a correction is a new version ('.implode(', ', $content).').');
            }
            if (! self::$correctingDates && $version->isDirty('effective_to') && in_array($was, self::APPROVED, true) && $version->getRawOriginal('effective_to') !== null) {
                throw new CompensationRuleViolation('An approved structure version is closed only once.');
            }
        });
        static::deleting(function (): void {
            throw new CompensationRuleViolation('Structure versions are never deleted; archive a draft instead.');
        });
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'grade_ids' => 'array',
            'parameters' => 'array',
            'applicability' => 'array',
            'employee_ids' => 'array',
            'pf_in_ctc' => 'boolean',
            'bonus_in_ctc' => 'boolean',
            'pf_charges_in_ctc' => 'boolean',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'archived_at' => 'datetime',
            'lock_version' => 'integer',
        ];
    }

    public function auditModule(): string
    {
        return 'compensation';
    }

    public function auditLabel(): string
    {
        // loadMissing, not a lazy load: strict mode refuses lazy loads on a version read in a list (the one an approval supersedes).
        return ($this->loadMissing('structure')->structure?->code ?? 'Structure').' v'.$this->version;
    }

    public function structure(): BelongsTo
    {
        return $this->belongsTo(SalaryStructure::class, 'salary_structure_id');
    }

    public function components(): HasMany
    {
        return $this->hasMany(SalaryStructureComponent::class)->orderBy('sort_order');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return in_array($this->status, self::APPROVED, true);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /**
     * The lines as the structure formula check and preview read them, in calculation order.
     *
     * @return list<array{component: SalaryComponent, formula_override: ?string, sort_order: int}>
     */
    public function formulaLines(): array
    {
        return $this->components()->with('component')->get()->filter(fn (SalaryStructureComponent $line) => $line->component !== null)
            ->map(fn (SalaryStructureComponent $line) => ['component' => $line->component, 'formula_override' => $line->formula_override, 'sort_order' => (int) $line->sort_order])
            ->values()->all();
    }

    /** The balancing component (null = none), read safely on an instance created before the column existed in it. */
    public function balancingComponentId(): ?int
    {
        $id = $this->getAttributes()['balancing_component_id'] ?? null;

        return $id !== null ? (int) $id : null;
    }

    /** @return array{ctc_mode: string, balancing_component_id: ?int, pf_in_ctc: bool, bonus_in_ctc: bool, pf_charges_in_ctc: bool} what the formula check and preview need besides the lines */
    public function formulaOptions(): array
    {
        return ['ctc_mode' => (string) ($this->getAttributes()['ctc_mode'] ?? 'ctc'), 'balancing_component_id' => $this->balancingComponentId()] + $this->ctcChoices();
    }

    /** @return array{pf_in_ctc: bool, bonus_in_ctc: bool, pf_charges_in_ctc: bool} whether the company's PF, the statutory bonus and the PF charges are part of the CTC (CTC_CHOICES) */
    public function ctcChoices(): array
    {
        return array_map('boolval', array_replace(self::CTC_CHOICES, array_filter(array_intersect_key($this->getAttributes(), self::CTC_CHOICES), fn (mixed $value) => $value !== null)));
    }

    /**
     * The choices as sentences: "Company PF is part of the CTC". The PF charges where they are: over the CTC with the company's
     * PF, whatever their own choice.
     *
     * @param  array{pf_in_ctc: bool, bonus_in_ctc: bool, pf_charges_in_ctc?: bool}  $choices
     * @return list<string>
     */
    public static function choiceSentences(array $choices): array
    {
        $where = fn (bool $inside): string => $inside ? 'part of the CTC' : 'over the CTC';

        return ['Company PF is '.$where($choices['pf_in_ctc']), 'PF admin and EDLI charges are '.$where($choices['pf_in_ctc'] && ($choices['pf_charges_in_ctc'] ?? true)),
            'Statutory bonus is '.$where($choices['bonus_in_ctc'])];
    }

    public function balancingComponent(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'balancing_component_id');
    }

    /**
     * Position dimensions a version can be narrowed to besides its company: column => label. Grades keep
     * their own column (grade_ids); every other dimension lives in `applicability`.
     *
     * @return array<string, string>
     */
    public static function dimensions(): array
    {
        return collect(EmployeePosition::DIMENSIONS)->except('company_id')->map(fn (array $d) => $d[1])->all();
    }

    /** @return array<string, list<int>> position column => the ids the version is narrowed to (grade included) */
    public function restrictions(): array
    {
        $all = ['grade_id' => $this->grade_ids ?? []] + (array) ($this->applicability ?? []);

        return collect(self::dimensions())->map(fn ($label, string $column) => array_map('intval', (array) ($all[$column] ?? [])))->filter()->all();
    }

    /**
     * Employees the version names (owner, 2026-12-10), read safely on an instance created before the column existed in it.
     *
     * @return list<int>
     */
    public function employeeIds(): array
    {
        $ids = $this->getAttributes()['employee_ids'] ?? null;
        $ids = is_string($ids) ? json_decode($ids, true) : $ids;

        return array_values(array_map('intval', array_filter((array) $ids)));
    }

    /** Whether the version names this employee. */
    public function names(?int $employeeId): bool
    {
        return $employeeId !== null && in_array($employeeId, $this->employeeIds(), true);
    }

    /**
     * The first dimension of an employee's position (column => id) the version does not cover, as a
     * lower-case label; null when it applies. Within one dimension the listed values are alternatives;
     * every narrowed dimension must match, so a position without a value there does not match.
     *
     * Owner, 2026-12-10: an employee the version names is covered whatever their position (only their company must
     * match); a version that names employees and is narrowed by nothing else covers only them ("named employees").
     */
    public function mismatch(array $position, ?int $employeeId = null): ?string
    {
        if ($this->company_id !== null && filled($position['company_id'] ?? null) && (int) $position['company_id'] !== (int) $this->company_id) {
            return 'company';
        }
        if ($this->names($employeeId)) {
            return null;
        }
        $restrictions = $this->restrictions();
        if ($restrictions === [] && $this->employeeIds() !== []) {
            return self::NAMED_ONLY;
        }
        foreach ($restrictions as $column => $ids) {
            if (! in_array((int) ($position[$column] ?? 0), $ids, true)) {
                return strtolower(self::dimensions()[$column]);
            }
        }

        return null;
    }

    /** A version applies to a position when it covers its company and every dimension it is narrowed by, or names the employee. */
    public function appliesTo(array $position, ?int $employeeId = null): bool
    {
        return $this->mismatch($position, $employeeId) === null;
    }

    /**
     * "does not apply to this employee's grade" / "is only for the employees it names": the end of a sentence that
     * starts with the structure, for a mismatch() result.
     */
    public static function mismatchText(string $mismatch, string $whose = "this employee's"): string
    {
        return $mismatch === self::NAMED_ONLY ? 'is only for the employees it names' : "does not apply to {$whose} {$mismatch}";
    }
}
