<?php

namespace App\Domain\Exit\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * RMS contract 1.4 (owner, 2026-12-22): a recruitment system's word that a person it handed over has left, waiting for HR.
 * pending → approved (the exit opened through Exits, exit_case_id) / rejected (with the reason the recruitment system is
 * sent) / withdrawn (by the recruitment system while it waited). `open_key` ("employee:<id>") only while pending, unique per
 * tenant. Written only by RecruitmentSeparations; never deleted.
 */
#[Fillable(['tenant_id', 'integration_system_id', 'inbound_event_id', 'employee_id', 'recruitment_hand_over_id', 'rms_reference', 'application_reference', 'status', 'open_key',
    'exit_type', 'rms_reason', 'rms_reason_label', 'remarks', 'joined_on', 'last_working_day', 'days_served', 'alert', 'raised_by_name', 'raised_by_email', 'raised_at',
    'decided_by', 'decided_at', 'decision_note', 'exit_case_id', 'withdrawn_at', 'withdrawal_reason'])]
class RecruitmentSeparationRequest extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const STATUSES = ['pending' => 'Waiting for HR', 'approved' => 'Approved: exit opened', 'rejected' => 'Not approved', 'withdrawn' => 'Withdrawn by recruitment'];

    /** How early the person left, as the recruitment system worked it out (10 days, a month). */
    public const ALERTS = ['high' => 'High alert', 'medium' => 'Medium alert', 'normal' => 'Normal'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['joined_on' => 'date', 'last_working_day' => 'date', 'days_served' => 'integer', 'raised_at' => 'datetime', 'decided_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    public function auditModule(): string
    {
        return 'exit';
    }

    public function auditLabel(): string
    {
        return 'Separation from recruitment '.$this->rms_reference;
    }

    public function auditSensitiveAttributes(): array
    {
        return ['remarks', 'decision_note', 'raised_by_email'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function system(): BelongsTo
    {
        return $this->belongsTo(IntegrationSystem::class, 'integration_system_id');
    }

    public function handOver(): BelongsTo
    {
        return $this->belongsTo(RecruitmentHandOver::class, 'recruitment_hand_over_id');
    }

    public function exitCase(): BelongsTo
    {
        return $this->belongsTo(ExitCase::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function alertLabel(): string
    {
        return self::ALERTS[$this->alert] ?? 'Normal';
    }
}
