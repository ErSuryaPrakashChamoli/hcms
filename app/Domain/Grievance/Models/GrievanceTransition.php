<?php

namespace App\Domain\Grievance\Models;

use App\Domain\Identity\Models\User;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * HCM programme K (2026-12-14): one change on a grievance case — its history. Kinds:
 * - `status`: from → to status (who, when, the note given);
 * - `assignment`: the handler before → after;
 * - `access`: a user granted access, with the reason;
 * - `escalation`: the level before → reached, what was overdue and who was told (recipient_user_ids).
 *
 * Append-only; each change is also audited on the case. Who may read it: Grievances::historyView().
 */
#[Fillable(['tenant_id', 'grievance_id', 'kind', 'from_value', 'to_value', 'from_user_id', 'to_user_id', 'actor_id', 'via', 'note', 'recipient_user_ids', 'operation_id'])]
class GrievanceTransition extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const KINDS = ['status' => 'Status', 'assignment' => 'Handler', 'access' => 'Access', 'escalation' => 'Escalation'];

    protected $attributes = ['via' => 'user'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Grievance history is append-only.'));
        static::deleting(fn () => throw new RuntimeException('Grievance history is append-only.'));
    }

    protected function casts(): array
    {
        return ['recipient_user_ids' => 'array'];
    }

    public function grievance(): BelongsTo
    {
        return $this->belongsTo(Grievance::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }
}
