<?php

namespace App\Domain\Chat\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A message, a note about the group (kind note) or a finished call (kind call). */
#[Fillable(['tenant_id', 'conversation_id', 'user_id', 'kind', 'body', 'meta', 'removed_at'])]
class ChatMessage extends Model
{
    use BelongsToTenant;

    protected $attributes = ['kind' => 'text'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'removed_at' => 'datetime'];
    }
}
