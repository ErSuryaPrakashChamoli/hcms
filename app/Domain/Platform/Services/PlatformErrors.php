<?php

namespace App\Domain\Platform\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Models\PlatformError;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Support\PlatformOperator;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Operability: the operators' read model of recorded errors (Platform → Errors), "mark resolved" (operator and reason,
 * platform chain) and the retention prune. A resolved error that occurs again opens again and alerts (ErrorTracker).
 */
final class PlatformErrors
{
    public const SOURCES = ['web', 'queue', 'console'];

    public function __construct(private readonly AuditRecorder $audit) {}

    /** @return Collection<int, PlatformError> most recently seen first */
    public function list(?string $status = PlatformError::OPEN, ?string $source = null, int $limit = 100): Collection
    {
        return PlatformError::query()
            ->when(in_array($status, [PlatformError::OPEN, PlatformError::RESOLVED], true), fn ($q) => $q->where('status', $status))
            ->when(in_array($source, self::SOURCES, true), fn ($q) => $q->where('last_source', $source))
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->limit(max(1, min($limit, 500)))
            ->get();
    }

    public function find(int $id): ?PlatformError
    {
        return PlatformError::query()->with('resolver:id,name')->find($id);
    }

    /**
     * Tenant names for the errors' last tenant ids, in one query.
     *
     * @param  iterable<PlatformError>  $errors
     * @return array<int, string>
     */
    public function tenantNames(iterable $errors): array
    {
        $ids = collect($errors)->pluck('last_tenant_id')->filter()->unique()->values()->all();

        return $ids === [] ? [] : Tenant::query()->whereKey($ids)->pluck('name', 'id')->all();
    }

    /** @return array{open: int, recent: int} open errors, and errors seen in the last 24 hours */
    public function summary(): array
    {
        return [
            'open' => PlatformError::query()->where('status', PlatformError::OPEN)->count(),
            'recent' => PlatformError::query()->where('last_seen_at', '>=', now()->subDay())->count(),
        ];
    }

    public function resolve(PlatformError $error, ?User $actor, ?string $reason): void
    {
        $actor = PlatformOperator::assert($actor, 'resolve errors');
        $reason = PlatformOperator::reason($reason);

        // Conditional: two operators at once resolve it once; an occurrence in between keeps it open.
        $updated = PlatformError::query()->whereKey($error->getKey())->where('status', PlatformError::OPEN)
            ->update(['status' => PlatformError::RESOLVED, 'resolved_at' => now(), 'resolved_by' => $actor->getKey(), 'alert_pending' => null]);
        if ($updated === 0) {
            throw new RuntimeException('This error is already resolved.');
        }

        $this->audit->record(AuditAction::PlatformErrorResolved, 'platform', null, [], $reason,
            entityLabel: 'Error '.$error->shortClass().' ('.$error->file.':'.$error->line.')', actor: $actor, platform: true,
            metadata: array_filter([
                'error_id' => $error->getKey(), 'exception_class' => $error->exception_class, 'location' => $error->file.':'.$error->line,
                'occurrences' => $error->occurrences, 'subject_tenant_id' => $error->last_tenant_id,
            ], fn ($v) => $v !== null));
    }

    /** Deletes errors not seen for $days days, at most 1,000 rows per statement. */
    public function prune(int $days): int
    {
        $cutoff = now()->subDays(max(1, $days));
        $deleted = 0;
        do {
            $ids = PlatformError::query()->where('last_seen_at', '<', $cutoff)->orderBy('id')->limit(1000)->pluck('id');
            $batch = $ids->isEmpty() ? 0 : PlatformError::query()->whereKey($ids->all())->delete();
            $deleted += $batch;
        } while ($batch === 1000);

        return $deleted;
    }
}
