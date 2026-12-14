<?php

namespace App\Domain\Exit\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit finding C7: HR's decision on a resignation's notice shortfall — `buyout` (the employee pays it: a NOTICE_BUYOUT
 * deduction in the full and final settlement) or `waiver` (the organisation waives it: no recovery line).
 * pending (when buy-outs and waivers need approval) → in_force, or rejected; cancelled when called off or replaced.
 * Written only by NoticeDecisions; never deleted.
 */
#[Fillable(['tenant_id', 'exit_case_id', 'employee_id', 'kind', 'shortfall_days', 'reason', 'status', 'open_key', 'recorded_by', 'decided_by', 'decided_at', 'decision_note', 'cancelled_by', 'cancelled_at', 'cancel_reason'])]
class ExitNoticeDecision extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const KINDS = ['buyout' => 'Notice buy-out', 'waiver' => 'Notice waiver'];

    public const STATUSES = ['pending' => 'Waiting for approval', 'in_force' => 'In force', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];

    protected $attributes = ['status' => 'in_force', 'decided_by' => null, 'decided_at' => null, 'decision_note' => null, 'cancelled_by' => null, 'cancelled_at' => null, 'cancel_reason' => null];

    protected function casts(): array
    {
        return ['shortfall_days' => 'integer', 'decided_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function auditModule(): string
    {
        return 'exit';
    }

    public function auditLabel(): string
    {
        return (self::KINDS[$this->kind] ?? 'Notice decision').' '.$this->reference();
    }

    public function auditSensitiveAttributes(): array
    {
        return ['reason', 'decision_note', 'cancel_reason'];
    }

    public function reference(): string
    {
        return 'END-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? (string) $this->kind;
    }

    public function exitCase(): BelongsTo
    {
        return $this->belongsTo(ExitCase::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isInForce(): bool
    {
        return $this->status === 'in_force';
    }
}
