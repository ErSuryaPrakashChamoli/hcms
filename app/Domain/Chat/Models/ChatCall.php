<?php

namespace App\Domain\Chat\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A voice call in a conversation. The sound goes between the browsers; only who was in it, and when, is kept. */
#[Fillable(['tenant_id', 'conversation_id', 'started_by', 'answered_at', 'ended_at'])]
class ChatCall extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<ChatConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }

    /** @return HasMany<ChatCallParticipant, $this> */
    public function participants(): HasMany
    {
        return $this->hasMany(ChatCallParticipant::class, 'call_id');
    }
}
