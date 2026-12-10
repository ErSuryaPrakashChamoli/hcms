<?php

namespace App\Console\Commands;

use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Services\CompensationCycles;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRunner;
use Illuminate\Console\Command;
use Throwable;

/**
 * Owner, 2026-12-07: running a salary upload now submits its cycle for review (SalaryImports::run). Uploads run before
 * that stayed drafts nobody but the uploader could move, so the next person had nothing to approve. This submits every
 * salary upload cycle still in draft, as its uploader, the way the upload would now. deploy.sh runs it on every deploy;
 * with nothing in draft it does nothing. Only salary uploads: a merit cycle in draft is still being prepared.
 */
class SubmitDraftSalaryUploads extends Command
{
    protected $signature = 'humiq:compensation:submit-draft-uploads {--tenant=} {--dry-run : List them without submitting}';

    protected $description = 'Submit salary upload cycles still in draft for review, as their uploader';

    public function handle(TenantContext $tenants, CompensationCycles $cycles): int
    {
        $runner = TenantRunner::for($this);

        Tenant::query()
            ->when($this->option('tenant'), fn ($q, $t) => $q->where('slug', $t)->orWhere('id', $t))
            ->orderBy('id')
            ->each($runner->isolate(function (Tenant $tenant) use ($tenants, $cycles) {
                $tenants->runAs($tenant, function () use ($tenant, $cycles) {
                    $drafts = CompensationCycle::query()->withoutGlobalScope(AccessScope::class)
                        ->where('cycle_type', CompensationCycle::UPLOAD)->where('status', 'draft')->where('employee_count', '>', 0)->orderBy('id')->get();
                    foreach ($drafts as $cycle) {
                        $uploader = User::query()->find($cycle->prepared_by);
                        $what = "{$tenant->slug}: {$cycle->code} ({$cycle->name}, {$cycle->employee_count} employee(s))";
                        if ($uploader === null) {
                            $this->warn("{$what}: its uploader no longer exists; cancel it and upload again.");

                            continue;
                        }
                        if ($this->option('dry-run')) {
                            $this->line("{$what}: would be submitted as {$uploader->name}");

                            continue;
                        }
                        // The reason a cycle cannot go stays on its record too (the upload and the cycle show it).
                        try {
                            $reason = $cycles->sendForReview($cycle, $uploader);
                        } catch (Throwable $e) {
                            report($e);
                            $reason = $e->getMessage();
                        }
                        $reason === null
                            ? $this->info("{$what}: submitted for review as {$uploader->name}")
                            : $this->warn("{$what}: not submitted: {$reason}");
                    }
                });
            }));

        return $runner->exitCode();
    }
}
