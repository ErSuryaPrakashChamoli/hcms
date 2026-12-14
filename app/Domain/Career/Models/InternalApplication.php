<?php

namespace App\Domain\Career\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\TransferRequest;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Capability matrix row J: a current employee's application to an internal opening. Confidential: visible only to the
 * employee, the people who run the opening (HR within scope, its hiring manager) and — only while the organisation
 * setting says so and it was on when they applied — the employee's manager (InternalMobilityAccess). Status moves follow
 * TRANSITIONS and are audited (the note masked); rejected and withdrawn are final. One live application per person and
 * opening (active_key unique). Never edited otherwise, never deleted.
 */
#[Fillable(['tenant_id', 'internal_opening_id', 'employee_id', 'note', 'status', 'active_key', 'manager_informed', 'applied_at', 'status_changed_by', 'status_changed_at', 'status_note', 'transfer_request_id'])]
class InternalApplication extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const STATUSES = ['applied' => 'Applied', 'shortlisted' => 'Shortlisted', 'interview' => 'Interview', 'selected' => 'Selected', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'];

    public const TRANSITIONS = [
        'applied' => ['shortlisted', 'interview', 'selected', 'rejected', 'withdrawn'],
        'shortlisted' => ['interview', 'selected', 'rejected', 'withdrawn'],
        'interview' => ['selected', 'rejected', 'withdrawn'],
        'selected' => ['withdrawn'],
        'rejected' => [],
        'withdrawn' => [],
    ];

    /** Moves the people who run an opening make (withdrawing is the employee's own act). */
    public const DECISIONS = ['shortlisted', 'interview', 'selected', 'rejected'];

    public const LIVE = ['applied', 'shortlisted', 'interview', 'selected'];

    private const CHANGEABLE = ['status', 'active_key', 'status_changed_by', 'status_changed_at', 'status_note', 'transfer_request_id', 'updated_at'];

    protected $attributes = ['status' => 'applied', 'manager_informed' => false];

    protected static function booted(): void
    {
        static::creating(fn (self $a) => $a->active_key = in_array($a->status, self::LIVE, true) ? $a->internal_opening_id.':'.$a->employee_id : null);
        static::updating(function (self $a) {
            $from = (string) $a->getRawOriginal('status');
            if (array_diff(array_keys($a->getDirty()), self::CHANGEABLE) !== []) {
                throw new \RuntimeException('An application is moved on or withdrawn, never edited.');
            }
            if ($a->isDirty('status') && ! in_array($a->status, self::TRANSITIONS[$from] ?? [], true)) {
                throw new \RuntimeException("An application cannot move from {$from} to {$a->status}.");
            }
            if (! in_array($from, self::LIVE, true)) {
                throw new \RuntimeException('This application is closed and read-only.');
            }
            if ($a->isDirty('status')) {
                $a->active_key = in_array($a->status, self::LIVE, true) ? $a->internal_opening_id.':'.$a->employee_id : null;
            }
        });
        static::deleting(fn () => throw new \RuntimeException('Applications are withdrawn or closed, never deleted.'));
    }

    protected function casts(): array
    {
        return ['manager_informed' => 'boolean', 'applied_at' => 'datetime', 'status_changed_at' => 'datetime'];
    }

    public function auditModule(): string
    {
        return 'career';
    }

    public function auditLabel(): string
    {
        return 'Internal application';
    }

    /** The employee's note and the reasons given for a move are masked in the audit trail. */
    public function auditSensitiveAttributes(): array
    {
        return [...config('humiq.audit.sensitive_attributes', []), 'note', 'status_note'];
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    public function opening(): BelongsTo
    {
        return $this->belongsTo(InternalOpening::class, 'internal_opening_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by');
    }

    public function transferRequest(): BelongsTo
    {
        return $this->belongsTo(TransferRequest::class);
    }
}
