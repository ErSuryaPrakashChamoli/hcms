<?php

namespace App\Domain\Chat\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** What one browser tells another so the two can connect; deleted once received. */
#[Fillable(['tenant_id', 'call_id', 'from_user_id', 'to_user_id', 'from_session', 'to_session', 'kind', 'payload'])]
class ChatCallSignal extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
