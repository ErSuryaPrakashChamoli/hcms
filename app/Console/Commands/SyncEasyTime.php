<?php

namespace App\Console\Commands;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Services\EasyTimeSync;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantRunner;
use Illuminate\Console\Command;

/**
 * 2026-12-22: read the punches added in EasyTime Pro since the last read into attendance (EasyTimeSync), for the
 * organisation EasyTime is switched on for (Platform → Tenants → EasyTime); with none this does nothing. --check shows
 * what a read would bring without storing anything.
 */
class SyncEasyTime extends Command
{
    protected $signature = 'humiq:attendance:easytime-sync {--tenant= : Organisation slug or id} {--device= : Device code} {--max= : Most rows to read (0 = all)} {--check : Show what would be read, store nothing}';

    protected $description = 'Read punches from EasyTime Pro into attendance';

    public function handle(TenantContext $tenants, EasyTimeSync $easyTime): int
    {
        $ids = $easyTime->readers()->pluck('id');
        if ($ids->isEmpty()) {
            $this->line('EasyTime is not switched on for any organisation (Platform → Tenants → EasyTime).');

            return self::SUCCESS;
        }

        $runner = TenantRunner::for($this);
        $failed = false;
        Tenant::query()->whereIn('id', $ids)
            ->when($this->option('tenant'), fn ($q, $t) => $q->where(fn ($q) => $q->where('slug', $t)->orWhere('id', $t)))
            ->orderBy('id')
            ->each($runner->isolate(function (Tenant $tenant) use ($tenants, &$failed) {
                $tenants->runAs($tenant, function () use ($tenant, &$failed) {
                    $sync = app(EasyTimeSync::class);
                    if (! $sync->allowed()) {
                        $this->warn($sync->configured() ? "{$tenant->slug}: EasyTime is not switched on here." : "{$tenant->slug}: this server has no EasyTime connection (DB_EASYTIME_HOST).");

                        return;
                    }
                    $devices = AttendanceDevice::query()->where('adapter', EasyTimeSync::ADAPTER)->where('status', 'active')
                        ->when($this->option('device'), fn ($q, $code) => $q->where('code', $code))->orderBy('id')->get();
                    if ($devices->isEmpty()) {
                        $this->line("{$tenant->slug}: no active EasyTime device.");
                    }
                    foreach ($devices as $device) {
                        $failed = ! ($this->option('check') ? $this->check($sync, $tenant, $device) : $this->read($sync, $tenant, $device)) || $failed;
                    }
                });
            }));

        return $failed ? self::FAILURE : $runner->exitCode();
    }

    private function read(EasyTimeSync $sync, Tenant $tenant, AttendanceDevice $device): bool
    {
        $max = $this->option('max');
        $r = $sync->sync($device, $max === null ? null : (int) $max);
        $line = "{$tenant->slug} / {$device->code}: read {$r['read']}, added {$r['accepted']}, already there {$r['duplicates']}, unknown code {$r['failed']}";
        if ($r['unknown'] !== []) {
            $line .= ' ('.implode(', ', array_slice($r['unknown'], 0, 15)).(count($r['unknown']) > 15 ? ', …' : '').')';
        }
        $this->line($line.($r['matched'] > 0 ? ", matched to their employee now {$r['matched']}" : '').($r['more'] ? ' — more to read' : ''));
        if ($r['error'] !== null) {
            $this->error("{$tenant->slug} / {$device->code}: {$r['error']}");

            return false;
        }

        return true;
    }

    private function check(EasyTimeSync $sync, Tenant $tenant, AttendanceDevice $device): bool
    {
        $p = $sync->preview($device);
        $this->line("{$tenant->slug} / {$device->code}: {$p['waiting']} punch(es) to read".($p['first'] ? " ({$p['first']} – {$p['last']})" : ''));
        $this->line("  codes: {$p['codes']}, known here {$p['matched']}, unknown ".count($p['unknown']).($p['unknown'] !== [] ? ' ('.implode(', ', array_slice($p['unknown'], 0, 20)).(count($p['unknown']) > 20 ? ', …' : '').')' : ''));
        $this->line('  EasyTime devices: '.collect($p['terminals'])->map(fn ($alias, $sn) => "{$sn} ({$alias})")->implode(', '));

        return true;
    }
}
