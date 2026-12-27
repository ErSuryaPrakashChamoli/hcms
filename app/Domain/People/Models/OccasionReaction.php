<?php

namespace App\Domain\People\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Models\User;
use App\Domain\People\Services\Occasions;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/** The emoji one colleague sent on an occasion (one per person and occasion; they may change it or take it back). */
#[Fillable(['tenant_id', 'occasion_id', 'user_id', 'reaction'])]
class OccasionReaction extends Model
{
    use Auditable, BelongsToTenant;

    protected static function booted(): void
    {
        static::saving(function (self $reaction): void {
            if (! array_key_exists((string) $reaction->reaction, Occasions::REACTIONS)) {
                throw new RuntimeException('Unknown reaction.');
            }
        });
    }

    public function auditModule(): string
    {
        return 'people';
    }

    public function auditLabel(): string
    {
        return 'Reaction on occasion #'.$this->occasion_id;
    }

    public function occasion(): BelongsTo
    {
        return $this->belongsTo(Occasion::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
