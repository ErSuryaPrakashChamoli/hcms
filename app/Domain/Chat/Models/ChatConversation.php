<?php

namespace App\Domain\Chat\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Two colleagues, or a group. Its members read it; an administrator only through ChatReview. */
#[Fillable(['tenant_id', 'kind', 'name', 'direct_key', 'created_by', 'last_message_id', 'last_message_at'])]
class ChatConversation extends Model
{
    use BelongsToTenant;

    public const DIRECT = 'direct';

    public const GROUP = 'group';

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    public function isGroup(): bool
    {
        return $this->kind === self::GROUP;
    }

    /** @return HasMany<ChatMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(ChatMember::class, 'conversation_id')->whereNull('left_at');
    }

    /** @return HasMany<ChatMember, $this> also those who left */
    public function everyone(): HasMany
    {
        return $this->hasMany(ChatMember::class, 'conversation_id');
    }

    /** @return HasMany<ChatMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'conversation_id');
    }
}
