<?php

namespace App\Console\Commands;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Platform\Services\DemoOrganisationReset;
use App\Domain\Platform\Support\DemoOrganisation;
use Database\Seeders\Demo\DemoOrganisation as DemoSeedIdentity;
use Database\Seeders\Demo\DemoOrganisationSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The demo organisation back to its starting data: everything in its tenant is deleted (DemoOrganisationReset), then the
 * demo seeders build it again in the same tenant, and the reset is recorded on the platform's audit chain. Scheduled every
 * night while humiq.demo.nightly_reset is on (routes/console.php); run by hand to reset it now.
 *
 * Every shared sign-in gets HUMIQ_DEMO_PASSWORD again, so without one the reset refuses to run: a password generated in
 * the night would lock everyone out. Without a demo organisation on the server it does nothing.
 */
class ResetDemoOrganisation extends Command
{
    protected $signature = 'humiq:demo:reset {--force : Do not ask first (the nightly run)}';

    protected $description = 'Reset the demo organisation to its starting data: everything visitors changed is removed';

    public function handle(DemoOrganisationReset $reset, AuditRecorder $audit): int
    {
        $tenant = DemoOrganisation::tenant();
        if ($tenant === null) {
            $this->info('There is no demo organisation on this server: nothing to reset.');

            return self::SUCCESS;
        }
        if (($why = $reset->refusal($tenant)) !== null) {
            $this->error($why);

            return self::FAILURE;
        }
        if (mb_strlen((string) config('humiq.demo.password', '')) < DemoSeedIdentity::MIN_PASSWORD_LENGTH) {
            $this->error('Set HUMIQ_DEMO_PASSWORD ('.DemoSeedIdentity::MIN_PASSWORD_LENGTH.'+ characters) in .env first: the reset gives every demo sign-in that password, and without it nobody would know the new one.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Delete everything in "'.$tenant->name.'" and build it again from the starting data?')) {
            $this->line('Nothing was reset.');

            return self::FAILURE;
        }

        $result = Cache::lock('humiq:demo:reset', 3600)->get(fn () => $this->reset($reset, $audit, $tenant->getKey()));
        if ($result === false) {
            $this->warn('A reset of the demo organisation is already running.');

            return self::FAILURE;
        }

        return $result;
    }

    private function reset(DemoOrganisationReset $reset, AuditRecorder $audit, int $tenantId): int
    {
        $started = microtime(true);
        $tenant = DemoOrganisation::tenant();
        if ($tenant === null || $tenant->getKey() !== $tenantId) {
            $this->error('The demo organisation changed while the reset was starting: nothing was reset.');

            return self::FAILURE;
        }
        try {
            $purged = $reset->purge($tenant);
        } catch (Throwable $e) {
            report($e);
            $this->error('The demo organisation was not reset (nothing was deleted): '.$e->getMessage());

            return self::FAILURE;
        }
        $this->line("Emptied: {$purged['rows']} rows in {$purged['tables']} tables, {$purged['files']} files.");

        try {
            // As db:seed runs a seeder: unguarded (the demo seeders fill attributes people never may).
            Model::unguarded(fn () => app(DemoOrganisationSeeder::class)->setContainer($this->laravel)->setCommand($this)->__invoke(['withBaseline' => false]));
        } catch (Throwable $e) {
            report($e);
            $this->error('The demo organisation was emptied but could not be built again: '.$e->getMessage());
            $this->line('Fix the cause, then run: php artisan humiq:demo:reset --force');

            return self::FAILURE;
        }

        $reset->forgetCaches($tenant);

        $seconds = (int) round(microtime(true) - $started);
        $audit->record(
            action: AuditAction::DemoOrganisationReset,
            module: 'platform',
            reason: $this->option('force') ? 'Nightly reset of the demo organisation' : 'Demo organisation reset by hand',
            entityLabel: "Tenant {$tenant->name}",
            metadata: ['subject_tenant_id' => $tenant->getKey(), 'subject_tenant' => $tenant->slug, 'rows_deleted' => $purged['rows'], 'files_deleted' => $purged['files'], 'seconds' => $seconds],
            platform: true,
        );
        $this->info("The demo organisation \"{$tenant->name}\" is back to its starting data ({$seconds} s).");

        return self::SUCCESS;
    }
}
