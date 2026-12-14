<?php

namespace App\Console\Commands;

use App\Domain\Documents\Services\DocumentRetention;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRunner;
use Illuminate\Console\Command;

/**
 * Documents governance: the daily retention run over employees' documents (DocumentRetention). Acts only for organisations
 * that switched it on (documents.retention.enabled) and only on document types with a rule; --dry-run lists what is due
 * for every organisation and changes nothing. Suspended organisations are included, like the retention purge.
 */
class ApplyDocumentRetention extends Command
{
    protected $signature = 'humiq:documents:retention {--tenant=} {--dry-run : List what is due and change nothing}';

    protected $description = 'Archive employee documents or delete their files per the document types\' retention rules (records and audit trail are kept)';

    public function handle(DocumentRetention $retention, TenantContext $tenants): int
    {
        $runner = TenantRunner::for($this);
        $dryRun = (bool) $this->option('dry-run');
        Tenant::query()->when($this->option('tenant'), fn ($q, $t) => $q->where('slug', $t)->orWhere('id', $t))->orderBy('id')
            ->each($runner->isolate(fn (Tenant $tenant) => $tenants->runAs($tenant, function () use ($tenant, $retention, $dryRun) {
                if ($retention->ruledTypes()->isEmpty()) {
                    return;
                }
                $on = $retention->enabled();
                $this->info("{$tenant->slug}: ".($dryRun ? 'preview' : ($on ? 'applying' : 'off (preview only)')));
                $result = $retention->run($dryRun || ! $on, fn (string $line) => $this->line('  '.$line), list: $dryRun);
                if (! $dryRun && $on) {
                    $this->line(sprintf('  archived %d, files deleted %d, on legal hold %d, skipped %d, failed %d%s', $result['archived'], $result['files_deleted'],
                        $result['held'], $result['skipped'], $result['failed'], $result['organisation_hold'] ? ', stopped by an organisation legal hold' : ''));
                }
            }), includeSuspended: true));

        return $runner->exitCode();
    }
}
