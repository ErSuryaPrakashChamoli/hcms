<?php

namespace App\Domain\Employment\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterTemplate;
use App\Support\EffectiveDating\HasEffectiveDates;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fixed-term contracts: one extension of a contract's end date. pending (waiting for approval, when
 * employee.contract.extension_requires_approval is on) → approved (the contract's end date moved to new_end_date) /
 * rejected / cancelled. effective_from … effective_to is the extended period. Written only by ContractExtensions; never
 * deleted, so the contract's end dates over time stay readable.
 */
#[Fillable(['tenant_id', 'employee_contract_id', 'employee_id', 'previous_end_date', 'new_end_date', 'effective_from', 'effective_to', 'reason', 'status', 'open_key',
    'letter_template_id', 'letter_id', 'requested_by', 'decided_by', 'decided_at', 'decision_note'])]
class ContractExtension extends Model
{
    use Auditable, BelongsToTenant, HasEffectiveDates;
    use ScopedByEmployee;

    public const STATUSES = ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['previous_end_date' => 'date', 'new_end_date' => 'date', 'effective_from' => 'date', 'effective_to' => 'date', 'decided_at' => 'datetime'];
    }

    public function auditModule(): string
    {
        return 'employment';
    }

    public function auditLabel(): string
    {
        return 'Contract extension '.$this->reference();
    }

    public function reference(): string
    {
        return 'CEX-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(EmployeeContract::class, 'employee_contract_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function letterTemplate(): BelongsTo
    {
        return $this->belongsTo(LetterTemplate::class);
    }

    public function letter(): BelongsTo
    {
        return $this->belongsTo(Letter::class);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
