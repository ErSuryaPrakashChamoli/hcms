<?php

namespace App\Domain\Chat\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Someone asked into a call. */
#[Fillable(['tenant_id', 'call_id', 'user_id', 'invited_by', 'status', 'session', 'muted', 'rung_at', 'joined_at', 'seen_at'])]
class ChatCallParticipant extends Model
{
    use BelongsToTenant;

    public const RINGING = 'ringing';

    public const JOINED = 'joined';

    public const DECLINED = 'declined';

    public const MISSED = 'missed';

    public const LEFT = 'left';

    protected $attributes = ['muted' => false];

    protected function casts(): array
    {
        return ['muted' => 'boolean', 'rung_at' => 'datetime', 'joined_at' => 'datetime', 'seen_at' => 'datetime'];
    }
}
