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

/** RMS integration: fetches a hand-over's queued documents (RecruitmentDocuments::transfer), outside the event's transaction. */
class TransferRecruitmentDocuments implements ShouldBeUnique, ShouldQueue, TenantAwareJob
{
    use Queueable;

    public int $tries = 1;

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
        if ($handOver !== null) {
            $documents->transfer($handOver);
        }
    }
}
