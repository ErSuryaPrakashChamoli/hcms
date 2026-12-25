<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Employment\Models\Employee;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 2026-12-22, once (migration 2027_03_25_100001): attendance moves off the server's UTC clock. Until then typed and
 * uploaded times ("09:30") were kept as 09:30 UTC and days were worked out on UTC whenever the work location had no time
 * zone; now times are read on the employee's attendance clock (AttendanceTimezone) and kept as the moments they are.
 *
 * - Punches typed, uploaded or read from a device without an offset (source manual / import / biometric, no
 *   source_timezone, and no offset in the text the device sent) are read again on the employee's attendance clock for
 *   their day; the zone is kept with them.
 *   Web and app punches were real moments already and stay as they are.
 * - Regularisation times (typed, no source_timezone yet) likewise; the zone is kept with them.
 * - The days that changed, and every other open day whose stored time zone is no longer the employee's, are worked out
 *   again. Days locked by payroll, and days in a closed attendance month, keep everything as it was: their figures and
 *   their stored times read the same as before.
 */
final class AttendanceClockRepair
{
    /** Punch sources whose times were wall-clock text read on the server's UTC. */
    public const WALL_CLOCK_SOURCES = ['manual', 'import', 'biometric'];

    public function __construct(private readonly TenantContext $tenants) {}

    /**
     * @param  (Closure(int $tenantId, int $done, int $total): void)|null  $progress  told every 250 days worked out again
     * @return array<int, array{punches: int, regularisations: int, days: int, kept: int}> per tenant id
     */
    public function run(?Closure $progress = null): array
    {
        $summary = [];
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $summary[(int) $tenant->id] = $this->tenants->runAs($tenant, fn () => $this->forTenant($progress === null ? null : fn (int $done, int $total) => $progress((int) $tenant->id, $done, $total)));
        }

        return $summary;
    }

    /**
     * @param  (Closure(int $done, int $total): void)|null  $progress
     * @return array{punches: int, regularisations: int, days: int, kept: int}
     */
    public function forTenant(?Closure $progress = null): array
    {
        $clock = app(AttendanceTimezone::class);
        $clock->forget();
        $closes = app(AttendanceMonthCloses::class);
        $app = (string) config('app.timezone');
        $touched = [];
        $counts = ['punches' => 0, 'regularisations' => 0, 'days' => 0, 'kept' => 0];
        $locked = function (int $employeeId, string $date) use ($closes): bool {
            return AttendanceRecord::query()->where('employee_id', $employeeId)->whereDate('date', $date)->where('is_locked', true)->exists()
                || $closes->isClosedDay($employeeId, $date);
        };

        DB::table('attendance_punches')->where('tenant_id', $this->tenants->id())->whereNotNull('employee_id')->whereNull('source_timezone')
            ->whereIn('source', self::WALL_CLOCK_SOURCES)->lazyById(500)
            ->each(function (object $punch) use ($clock, $locked, $app, &$touched, &$counts) {
                $wall = Carbon::parse($punch->punched_at, $app)->format('Y-m-d H:i:s');
                $date = substr($wall, 0, 10);
                $zone = $clock->forDay((int) $punch->employee_id, $date);
                $raw = is_string($punch->payload ?? null) ? (json_decode($punch->payload, true)['punched_at'] ?? null) : null;
                if ($zone === $app || (is_string($raw) && AttendanceTimezone::saysOffset($raw)) || $locked((int) $punch->employee_id, $date)) {
                    $counts['kept']++;

                    return;
                }
                $at = Carbon::parse($wall, $zone)->setTimezone($app);
                $update = ['punched_at' => $at->format('Y-m-d H:i:s'), 'source_timezone' => $zone];
                if (! ($punch->attendance_device_id && $punch->external_id)) {
                    $device = $punch->attendance_device_id ? AttendanceDevice::query()->find($punch->attendance_device_id) : null;
                    $update['fingerprint'] = app(PunchIngestion::class)->fingerprint($device, $punch->external_id, (int) $punch->employee_id, null, $at, (string) $punch->direction);
                }
                try {
                    DB::table('attendance_punches')->where('id', $punch->id)->update($update);
                } catch (UniqueConstraintViolationException) {
                    $counts['kept']++; // the same punch is on record already at that moment: leave this one as it was

                    return;
                }
                $counts['punches']++;
                $touched[(int) $punch->employee_id][$date] = true;
                $touched[(int) $punch->employee_id][Carbon::parse($date)->subDay()->toDateString()] = true; // an overnight shift
            });

        DB::table('attendance_regularisations')->where('tenant_id', $this->tenants->id())->whereNull('source_timezone')
            ->where(fn ($q) => $q->whereNotNull('requested_in')->orWhereNotNull('requested_out'))->lazyById(500)
            ->each(function (object $regularisation) use ($clock, $locked, $app, &$touched, &$counts) {
                $date = substr((string) $regularisation->date, 0, 10);
                $zone = $clock->forDay((int) $regularisation->employee_id, $date);
                if ($zone === $app || $locked((int) $regularisation->employee_id, $date)) {
                    return;
                }
                $moved = fn (?string $value) => $value === null ? null : Carbon::parse(Carbon::parse($value, $app)->format('Y-m-d H:i:s'), $zone)->setTimezone($app)->format('Y-m-d H:i:s');
                DB::table('attendance_regularisations')->where('id', $regularisation->id)
                    ->update(['requested_in' => $moved($regularisation->requested_in), 'requested_out' => $moved($regularisation->requested_out), 'source_timezone' => $zone]);
                $counts['regularisations']++;
                $touched[(int) $regularisation->employee_id][$date] = true;
            });

        // Open days whose stored zone is no longer the employee's (or whose times moved) are worked out again.
        AttendanceRecord::query()->where('is_locked', false)->select(['id', 'employee_id', 'date', 'timezone'])->lazyById(500)
            ->each(function (AttendanceRecord $record) use ($clock, &$touched) {
                $date = $record->date->toDateString();
                if ($record->timezone !== $clock->forDay((int) $record->employee_id, $date)) {
                    $touched[(int) $record->employee_id][$date] = true;
                }
            });

        $processor = app(AttendanceProcessor::class);
        $total = array_sum(array_map('count', $touched));
        $done = 0;
        foreach ($touched as $employeeId => $dates) {
            $employee = Employee::query()->find($employeeId);
            if ($employee === null) {
                continue;
            }
            foreach (array_keys($dates) as $date) {
                if ($progress !== null && ++$done % 250 === 0) {
                    $progress($done, $total);
                }
                if (AttendanceRecord::query()->where('employee_id', $employeeId)->whereDate('date', $date)->doesntExist()) {
                    continue; // a day never worked out stays so (no new absences appear)
                }
                try {
                    $processor->process($employee, $date);
                    $counts['days']++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $counts;
    }
}
