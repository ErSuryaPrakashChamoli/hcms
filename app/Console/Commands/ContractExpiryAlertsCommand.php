<?php

namespace App\Console\Commands;

use App\Domain\Employment\Services\ContractExpiryAlerts;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Fixed-term contracts: tell HR and the line manager that a contract is about to end (ContractExpiryAlerts), once per
 * contract and end date, for every tenant. No employee is exited automatically.
 */
class ContractExpiryAlertsCommand extends Command
{
    protected $signature = 'humiq:contracts:expiry-alerts {--date= : Run as of this date} {--tenant=}';

    protected $description = 'Alert HR and managers about contracts ending soon';

    public function handle(TenantContext $tenants, ContractExpiryAlerts $alerts): int
    {
        $runner = TenantRunner::for($this);
        $today = Carbon::parse($this->option('date') ?? now())->startOfDay();

        Tenant::query()
            ->when($this->option('tenant'), fn ($q, $t) => $q->where('slug', $t)->orWhere('id', $t))
            ->orderBy('id')
            ->each($runner->isolate(fn (Tenant $tenant) => $tenants->runAs($tenant, function () use ($tenant, $alerts, $today) {
                $this->line("{$tenant->slug}: ".$alerts->run($today).' contract(s) ending');
            })));

        return $runner->exitCode();
    }
}
