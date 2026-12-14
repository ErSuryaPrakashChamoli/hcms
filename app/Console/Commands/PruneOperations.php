<?php

namespace App\Console\Commands;

use App\Domain\Platform\Services\PlatformErrors;
use Illuminate\Console\Command;

/**
 * SaaS.8: failed jobs and job batches were never pruned (no queue:prune-* was scheduled). Daily, both are pruned after
 * humiq.health.failed_jobs_retention_hours (default 30 days). Platform-level: the queue tables have no tenant.
 * Operability: recorded errors not seen for humiq.errors.retention_days (default 90) are pruned too.
 */
class PruneOperations extends Command
{
    protected $signature = 'humiq:operations:prune';

    protected $description = 'Prune failed jobs, job batches and recorded errors older than the configured operational windows';

    public function handle(PlatformErrors $errors): int
    {
        $hours = (int) config('humiq.health.failed_jobs_retention_hours', 720);
        $failed = $this->call('queue:prune-failed', ['--hours' => $hours]);
        $batches = $this->call('queue:prune-batches', ['--hours' => $hours, '--unfinished' => $hours, '--cancelled' => $hours]);
        $this->info($errors->prune((int) config('humiq.errors.retention_days', 90)).' recorded error(s) pruned');

        return $failed === self::SUCCESS && $batches === self::SUCCESS ? self::SUCCESS : self::FAILURE;
    }
}
