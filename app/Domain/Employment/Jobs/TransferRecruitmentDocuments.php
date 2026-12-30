<?php

namespace App\Domain\Employment\Jobs;

use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\RecruitmentDocuments;
use App\Domain\Identity\Scopes\AccessScope;
use App\Support\Tenancy\Jobs\BindTenantContext;
use App\Support\Tenancy\Jobs\TenantAwareJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;

/**
 * RMS integration: fetches a hand-over's queued documents (RecruitmentDocuments::transfer), outside the event's transaction.
 * A recruitment system that cannot be reached is tried again after 1, 5 and 15 minutes, before the links expire; only then
 * is the document reported as not taken.
 */
class TransferRecruitmentDocuments implements ShouldBeUnique, ShouldQueue, TenantAwareJob
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    /** An error of our own is not repeated: only release() uses the tries. */
    public int $maxExceptions = 1;

    public int $timeout = 300;

    public function __construct(public ?int $tenantId, public int $handOverId) {}

    public function tenantId(): ?int
    {
        return $this->tenantId;
    }

    public function uniqueId(): string
    {
        return 'recruitment-documents-'.$this->tenantId.'-'.$this->handOverId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new BindTenantContext];
    }

    public function handle(RecruitmentDocuments $documents): void
    {
        $handOver = RecruitmentHandOver::query()->withoutGlobalScope(AccessScope::class)->find($this->handOverId);
        if ($handOver === null) {
            return;
        }
        $wait = $this->job === null || $this->job instanceof SyncJob ? null : $this->backoff[$this->attempts() - 1] ?? null;
        if ($documents->transfer($handOver, isLastTry: $wait === null)['again'] > 0) {
            $this->release($wait);
        }
    }
}
