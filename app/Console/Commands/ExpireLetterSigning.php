<?php

namespace App\Console\Commands;

use App\Domain\Letters\Services\LetterSigning;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Documents and letters — e-signature: letter signing requests past their expiry become expired, per tenant (audited on the
 * letter; whoever sent it is told). Idempotent: a closed request is never touched again. Hourly.
 */
class ExpireLetterSigning extends Command
{
    protected $signature = 'humiq:letters:esign-expire {--date= : Expire as of this moment (testing)} {--tenant=}';

    protected $description = 'Expire letter e-signing requests past their expiry';

    public function handle(TenantContext $tenants): int
    {
        $runner = TenantRunner::for($this);
        $now = $this->option('date') ? Carbon::parse($this->option('date')) : now();

        Tenant::query()
            ->when($this->option('tenant'), fn ($q, $t) => $q->where('slug', $t)->orWhere('id', $t))
            ->orderBy('id')
            ->each($runner->isolate(fn (Tenant $tenant) => $tenants->runAs($tenant, function () use ($tenant, $now) {
                $expired = app(LetterSigning::class)->expireDue($now);
                $this->info("{$tenant->slug}: {$expired} signing request(s) expired");
            })));

        return $runner->exitCode();
    }
}
