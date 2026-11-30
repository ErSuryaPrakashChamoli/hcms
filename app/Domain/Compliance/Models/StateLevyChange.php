<?php

namespace App\Domain\Compliance\Models;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * A state starting or stopping professional tax (levy PT) or its labour welfare fund contribution (levy LWF) from a
 * date, recorded by a platform administrator on Compliance → State PT & LWF. Read by StateLevies on top of the
 * India compliance catalogue. Platform-owned and append-only: never edited or deleted — a later change overrides it.
 *
 * @property string $state
 * @property string $levy
 * @property bool $levied
 * @property Carbon $effective_from
 */
class StateLevyChange extends Model
{
    public const LEVIES = ['PT' => 'Professional tax', 'LWF' => 'Labour welfare fund'];

    protected $table = 'compliance_state_levies';

    /** Maker-checker (AUD-01, R2): recorded pending, applied once a second platform administrator verifies it. */
    public const PENDING = 'pending';

    public const VERIFIED = 'verified';

    public const REJECTED = 'rejected';

    /** What may change after creation: only the verdict on a pending change. */
    private const VERDICT = ['status', 'verified_by', 'verified_by_label', 'verified_at', 'verification_notes', 'updated_at'];

    protected $fillable = ['jurisdiction', 'state', 'levy', 'levied', 'effective_from', 'reason', 'source_url', 'created_by', 'created_by_label',
        'status', 'verified_by', 'verified_by_label', 'verified_at', 'verification_notes'];

    protected $attributes = ['jurisdiction' => 'IN', 'status' => self::PENDING];

    protected static function booted(): void
    {
        static::updating(function (StateLevyChange $change) {
            if ($change->getOriginal('status') !== self::PENDING || array_diff(array_keys($change->getDirty()), self::VERDICT) !== []) {
                throw new RuntimeException('State levy changes are never edited; record a new change instead.');
            }
        });
        static::deleting(fn () => throw new RuntimeException('State levy changes are never deleted; record a new change instead.'));
    }

    protected function casts(): array
    {
        return ['levied' => 'boolean', 'effective_from' => 'date', 'verified_at' => 'datetime'];
    }

    public function isVerified(): bool
    {
        return $this->status === self::VERIFIED;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function label(): string
    {
        return (self::LEVIES[$this->levy] ?? $this->levy).' '.($this->levied ? 'charged' : 'not charged').' in '.$this->state.' from '.$this->effective_from->toDateString().' ('.$this->status.')';
    }
}
