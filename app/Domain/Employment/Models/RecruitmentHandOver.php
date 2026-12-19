<?php

namespace App\Domain\Employment\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\People\Models\Person;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * RMS integration (docs/architecture/rms-integration.md): one recruitment application a recruitment integration handed
 * over — its RMS references (business codes, never RMS ids), the offer as RMS last reported it, and the joiner HumIQ
 * created (or the returning employee HR linked).
 *
 * status: pending (offer known; the connection creates joiners on acceptance or on the formal hand-over) → upcoming (joiner created or linked) →
 * joined | not_joined; closed = withdrawn or declined before any joiner existed. Written only by RecruitmentHandOvers.
 *
 * returning: the joiner is an earlier employee (exited or alumni) HR linked; HR re-employs them on the day (Employees →
 * Re-employ), never the integration. position holds the names RMS sent (and under `codes` the HumIQ codes it chose), position_ids
 * what HumIQ resolved them to.
 *
 * The offered pay (the CTC of one year, how much of it is variable, the one-time joining bonus beside it) is draft
 * information for HR (encrypted, masked in the audit trail); it never reaches payroll.
 * field_versions keeps the time of the RMS event that last set each field, so an older event never overwrites it.
 *
 * Readers see the hand-overs of the employees in their access scope (one with no joiner yet only when unscoped); the
 * integration itself (RecruitmentHandOvers, webhooks, the lifecycle listener) reads every row.
 */
#[Fillable(['tenant_id', 'integration_system_id', 'candidate_reference', 'application_reference', 'offer_reference', 'requisition_reference', 'person_id', 'employee_id',
    'status', 'returning', 'offer_status', 'offer_released_at', 'offer_accepted_at', 'handover_reference', 'handed_over_at', 'preboarding_completed_at', 'expected_joining_date', 'offered_ctc', 'offered_variable_pay', 'offered_joining_bonus', 'offer_currency', 'salary_template', 'salary_structure_id',
    'position', 'position_ids', 'manager', 'documents', 'field_versions', 'not_joined_reason', 'last_event_type', 'last_event_at', 'last_inbound_event_id'])]
class RecruitmentHandOver extends Model
{
    use Auditable, BelongsToTenant, ScopedByEmployee;

    public const STATUSES = ['pending' => 'Joiner not created yet', 'upcoming' => 'Upcoming joiner', 'joined' => 'Joined', 'not_joined' => 'Not joined', 'closed' => 'Closed before joining'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'offered_ctc' => 'encrypted', 'offered_variable_pay' => 'encrypted', 'offered_joining_bonus' => 'encrypted', 'returning' => 'boolean', 'position' => 'array', 'position_ids' => 'array', 'manager' => 'array', 'documents' => 'array', 'field_versions' => 'array',
            'offer_released_at' => 'datetime', 'offer_accepted_at' => 'datetime', 'handed_over_at' => 'datetime', 'preboarding_completed_at' => 'datetime', 'expected_joining_date' => 'date', 'last_event_at' => 'datetime',
            'employee_id' => 'integer', 'person_id' => 'integer', 'salary_structure_id' => 'integer', 'last_inbound_event_id' => 'integer',
        ];
    }

    public function auditModule(): string
    {
        return 'integration';
    }

    public function auditLabel(): string
    {
        return "Recruitment hand-over {$this->application_reference}";
    }

    /** The offered pay is masked in the audit trail (its change is recorded, never the amount). */
    public function auditSensitiveAttributes(): array
    {
        return ['offered_ctc', 'offered_variable_pay', 'offered_joining_bonus'];
    }

    public function system(): BelongsTo
    {
        return $this->belongsTo(IntegrationSystem::class, 'integration_system_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** The RMS references as the webhooks carry them back. @return array<string, string> */
    public function references(): array
    {
        return array_filter([
            'candidate' => $this->candidate_reference, 'application' => $this->application_reference,
            'offer' => $this->offer_reference, 'requisition' => $this->requisition_reference,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** The hand-over of this employee from a recruitment integration (the latest), or null. */
    public static function forEmployee(Employee|int $employee, ?int $systemId = null): ?self
    {
        $id = $employee instanceof Employee ? (int) $employee->getKey() : $employee;

        return self::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $id)->when($systemId !== null, fn ($q) => $q->where('integration_system_id', $systemId))->latest('id')->first();
    }

    /** When the RMS event that last set this field happened (null = never set by an event). */
    public function versionOf(string $field): ?Carbon
    {
        $at = $this->field_versions[$field] ?? null;

        return is_string($at) ? Carbon::parse($at) : null;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['pending', 'upcoming'], true);
    }
}
