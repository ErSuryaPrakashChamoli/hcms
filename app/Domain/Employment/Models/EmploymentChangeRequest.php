<?php

namespace App\Domain\Employment\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Support\Money\IndianNumber;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * HCM programme (capability row B): a promotion or a reporting-manager change asked for before it happens, by the
 * employee's line manager (employee.team_changes) or by HR (employee.position). Written only by EmploymentChanges.
 *
 * - `changes` (promotion): the position attributes to change, as PromoteEmployeeAction takes them; `pay` (encrypted,
 *   masked in the audit trail): the pay change asked for, proposed through Compensation when the promotion is approved.
 * - `route`: workflow (a run on employee.promotion_requested / employee.manager_change_requested decides it), approval
 *   (the Approval Center) or direct (applied at once: HR raised it and the organisation lets HR apply its own).
 * - `open_key` ("employee:kind") is set only while pending: one open request of each kind per employee.
 * - Once approved it names what it wrote: the position row, the reporting line and the compensation proposal.
 */
#[Fillable(['tenant_id', 'employee_id', 'kind', 'effective_date', 'changes', 'new_manager_id', 'pay', 'reason', 'initiated_as', 'route', 'status', 'open_key', 'requested_by',
    'decided_by', 'decided_at', 'decision_note', 'employee_position_id', 'reporting_relationship_id', 'compensation_change_id'])]
class EmploymentChangeRequest extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const KINDS = ['promotion' => 'Promotion', 'manager_change' => 'Manager change'];

    public const STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];

    public const ROUTES = ['workflow' => 'Approval workflow', 'approval' => 'Approval Center', 'direct' => 'Applied at once'];

    public const INITIATORS = ['manager' => 'Line manager', 'hr' => 'HR'];

    protected $attributes = ['status' => 'pending'];

    /**
     * What the employment data requirements found when the promotion was applied (Warn), for the screen that applied it;
     * never stored (the audit event of the position change keeps them).
     *
     * @var list<string>
     */
    public array $requirementWarnings = [];

    protected function casts(): array
    {
        return ['effective_date' => 'date', 'changes' => 'array', 'pay' => 'encrypted:array', 'decided_at' => 'datetime'];
    }

    public function auditModule(): string
    {
        return 'employment';
    }

    public function auditLabel(): string
    {
        return (self::KINDS[$this->kind] ?? 'Change').' request '.$this->reference();
    }

    /** @return list<string> */
    public function auditExcludedAttributes(): array
    {
        return [...(array) config('humiq.audit.ignored_attributes', []), 'open_key'];
    }

    /** @return list<string> the pay asked for never reaches the audit trail in clear */
    public function auditSensitiveAttributes(): array
    {
        return [...(array) config('humiq.audit.sensitive_attributes', []), 'pay'];
    }

    /** "ECR-000012": the reference the applied change carries (audit reason, timeline). */
    public function reference(): string
    {
        return 'ECR-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? (string) $this->kind;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function newManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'new_manager_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(EmployeePosition::class, 'employee_position_id');
    }

    /** "Designation → Team Lead, Grade → G5, Manager → Asha Rao, Pay +10%": what the request changes, by name. */
    public function summary(): string
    {
        $parts = [];
        foreach ((array) ($this->getAttribute('changes') ?? []) as $dimension => $id) {
            if (! array_key_exists($dimension, EmployeePosition::DIMENSIONS) || blank($id)) {
                continue;
            }
            [$relation, $label] = EmployeePosition::DIMENSIONS[$dimension];
            $name = (new EmployeePosition)->{$relation}()->getRelated()->newQuery()->whereKey($id)->value('name');
            $parts[] = $label.' → '.($name ?? '#'.$id);
        }
        if ($this->new_manager_id !== null) {
            $manager = Employee::query()->withoutGlobalScope(AccessScope::class)->with('person')->find($this->new_manager_id);
            $parts[] = 'Manager → '.($manager?->display_name ?? '#'.$this->new_manager_id);
        }
        if (($pay = $this->payLabel()) !== null) {
            $parts[] = $pay;
        }

        return implode(', ', $parts);
    }

    /** "Pay +10%" / "Pay → 12,00,000.00 a year", or null when no pay change was asked for. */
    public function payLabel(): ?string
    {
        $pay = (array) ($this->pay ?? []);
        if ($pay === []) {
            return null;
        }

        return ($pay['ctc_mode'] ?? null) === 'percent'
            ? 'Pay +'.rtrim(rtrim(IndianNumber::format((float) ($pay['increase_percent'] ?? 0), 2), '0'), '.').'%'
            : 'Pay → '.IndianNumber::format((float) ($pay['ctc_annual'] ?? 0), 2).' a year';
    }
}
