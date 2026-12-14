<?php

namespace App\Domain\Platform\Models;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Operability: one distinct error seen by the error reporter (platform-level, no tenant scope; operators only). Written by
 * ErrorTracker with the query builder (never through model events); resolved by PlatformErrors, audited there.
 */
#[Fillable(['fingerprint', 'exception_class', 'message', 'file', 'line', 'status', 'occurrences', 'first_seen_at', 'last_seen_at', 'environment',
    'last_tenant_id', 'last_source', 'last_context', 'sample', 'window_started_at', 'window_count', 'alert_pending', 'alerted_at', 'resolved_at', 'resolved_by'])]
class PlatformError extends Model
{
    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected function casts(): array
    {
        return [
            'line' => 'integer', 'occurrences' => 'integer', 'window_count' => 'integer', 'last_tenant_id' => 'integer', 'sample' => 'array',
            'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'window_started_at' => 'datetime', 'alerted_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function shortClass(): string
    {
        return class_basename($this->exception_class);
    }
}
