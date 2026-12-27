<?php

namespace App\Domain\Chat\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone's place in a conversation: how far they have read, and whether they run the group. */
#[Fillable(['tenant_id', 'conversation_id', 'user_id', 'is_admin', 'last_read_id', 'sees_after_id', 'left_at'])]
class ChatMember extends Model
{
    use BelongsToTenant;

    protected $attributes = ['is_admin' => false, 'last_read_id' => 0, 'sees_after_id' => 0];

    protected function casts(): array
    {
        return ['is_admin' => 'boolean', 'last_read_id' => 'integer', 'sees_after_id' => 'integer', 'left_at' => 'datetime'];
    }

    /** @return BelongsTo<ChatConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }
}
