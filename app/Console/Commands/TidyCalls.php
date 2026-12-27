<?php

namespace App\Console\Commands;

use App\Domain\Chat\Services\Calls;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRunner;
use Illuminate\Console\Command;

/** Ends calls nobody's browser is minding any more: everyone closed the laptop, or the caller vanished while it rang. */
class TidyCalls extends Command
{
    protected $signature = 'humiq:chat:tidy';

    protected $description = 'End voice calls whose browsers have gone away';

    public function handle(TenantContext $tenants, Calls $calls): int
    {
        $runner = TenantRunner::for($this);
        Tenant::query()->orderBy('id')->each($runner->isolate(fn (Tenant $tenant) => $tenants->runAs($tenant, fn () => $calls->tidy())));

        return $runner->exitCode();
    }
}
