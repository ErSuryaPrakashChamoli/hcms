<?php

namespace App\Domain\Assets\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Employment\Models\Employee;
use App\Domain\Exit\Models\FinalSettlement;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Identity\Models\User;
use App\Support\Money\IndianNumber;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What an employee owes for an asset lost or returned damaged (capability matrix row L).
 * pending (to assess) → open (assessed amount) → recovered (full and final settlement, or directly) | waived.
 * Pending and open charges keep the employee's asset clearance open; open ones are deducted in the full and final
 * settlement. Written only by AssetLiabilities; never deleted.
 */
#[Fillable(['tenant_id', 'asset_id', 'employee_id', 'asset_assignment_id', 'kind', 'status', 'amount', 'reason', 'evidence_path', 'evidence_name', 'open_key',
    'raised_by', 'assessed_by', 'assessed_at', 'recovered_via', 'final_settlement_id', 'closed_by', 'closed_at', 'closed_note'])]
class AssetLiability extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    public const KINDS = ['lost' => 'Lost', 'damaged' => 'Damaged'];

    public const STATUSES = ['pending' => 'To assess', 'open' => 'To recover', 'recovered' => 'Recovered', 'waived' => 'Waived'];

    /** Still owed or still to assess: keeps the asset clearance open. */
    public const UNRESOLVED = ['pending', 'open'];

    protected $attributes = ['status' => 'pending', 'amount' => null, 'evidence_path' => null, 'evidence_name' => null, 'recovered_via' => null, 'final_settlement_id' => null, 'closed_note' => null];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'assessed_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function auditModule(): string
    {
        return 'assets';
    }

    public function auditLabel(): string
    {
        return 'Asset charge '.$this->reference();
    }

    public function auditSensitiveAttributes(): array
    {
        return ['reason', 'closed_note'];
    }

    public function reference(): string
    {
        return 'ACH-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(AssetAssignment::class, 'asset_assignment_id');
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(FinalSettlement::class, 'final_settlement_id');
    }

    public function raiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isUnresolved(): bool
    {
        return in_array($this->status, self::UNRESOLVED, true);
    }

    /** A short line for refusals and the settlement: "Laptop [LT-1] lost, 15,000.00" (no amount while to assess). */
    public function describe(): string
    {
        $asset = $this->relationLoaded('asset') ? $this->asset : $this->asset()->first();
        $what = $asset !== null ? "{$asset->name} [{$asset->asset_tag}]" : 'Asset';

        return $what.' '.strtolower(self::KINDS[$this->kind] ?? $this->kind).(($this->getAttributes()['amount'] ?? null) !== null ? ', '.IndianNumber::format((float) $this->amount, 2) : ', to assess');
    }
}
