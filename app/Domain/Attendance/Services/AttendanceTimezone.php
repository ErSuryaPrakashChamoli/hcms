<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\Shift;
use App\Domain\Employment\Models\Employee;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Business timezone for an employee's attendance day (Phase 2 §9): the work location effective on the date, then the
 * shift's timezone, then the company's, then the organisation's, then the application's. Punches are stored as the
 * moments they are, in the application timezone (UTC), and converted only for the calculation and for display.
 *
 * 2026-12-22: the fallback was the application's UTC, so with no location time zone (the usual case) a 09:30 shift was
 * read as 09:30 UTC (15:00 in India) while device punches arrive as real moments. Typed and uploaded times
 * ("2026-12-22 09:30") were read on UTC as well. Both now go through here: moment() reads a wall-clock time on the
 * employee's attendance clock for that day.
 *
 * Bound as a scoped service: answers are remembered for one request or job.
 */
final class AttendanceTimezone
{
    /** @var array<string, string> */
    private array $memo = [];

    /** @var array<string, true>|null */
    private static ?array $known = null;

    public function for(Employee $employee, ?Shift $shift, Carbon $date): string
    {
        $key = 'for|'.$employee->getKey().'|'.($shift?->getKey() ?? '-').'|'.$date->toDateString();

        return $this->memo[$key] ??= $this->resolve($employee, $shift, $date);
    }

    /** The zone of an employee's day without a shift in hand: the day's shift is resolved as the calculation does. */
    public function forDay(Employee|int $employee, CarbonInterface|string $date): string
    {
        $day = Carbon::parse($date instanceof CarbonInterface ? $date->toDateString() : substr((string) $date, 0, 10))->startOfDay();
        $id = $employee instanceof Employee ? $employee->getKey() : $employee;
        $key = 'day|'.$id.'|'.$day->toDateString();
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $model = $employee instanceof Employee ? $employee : Employee::query()->find($employee);
        if ($model === null) {
            return $this->memo[$key] = $this->organisation();
        }
        try {
            $shift = app(ShiftResolver::class)->resolve($model, $day)['shift'] ?? null;
        } catch (Throwable) {
            $shift = null;
        }

        return $this->memo[$key] = $this->for($model, $shift instanceof Shift ? $shift : null, $day);
    }

    /** A moment (a punch) on the employee's attendance clock: its day is read on the organisation's clock first. */
    public function local(Employee|int $employee, CarbonInterface $moment): Carbon
    {
        $day = Carbon::instance($moment)->setTimezone($this->organisation());

        return Carbon::instance($moment)->setTimezone($this->forDay($employee, $day->toDateString()));
    }

    /**
     * A date on the employee's attendance clock as the moments it starts and ends (application zone).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function dayRange(Employee|int $employee, CarbonInterface|string $date): array
    {
        $day = $date instanceof CarbonInterface ? $date->toDateString() : substr((string) $date, 0, 10);
        $start = Carbon::parse($day.' 00:00:00', $this->forDay($employee, $day));

        return [$start->copy()->setTimezone(config('app.timezone')), $start->copy()->addDay()->subSecond()->setTimezone(config('app.timezone'))];
    }

    /**
     * The employee's today on their attendance clock: the date, and the moments it starts and ends (application zone).
     *
     * @return array{0: string, 1: Carbon, 2: Carbon}
     */
    public function today(Employee|int $employee): array
    {
        $start = $this->local($employee, now())->startOfDay();

        return [$start->toDateString(), $start->copy()->setTimezone(config('app.timezone')), $start->copy()->addDay()->subSecond()->setTimezone(config('app.timezone'))];
    }

    /** The organisation's zone (the tenant's), else the application's. */
    public function organisation(?int $tenantId = null): string
    {
        $tenant = app(TenantContext::class)->current();
        $zone = $tenant !== null && ($tenantId === null || (int) $tenant->getKey() === $tenantId)
            ? ($tenant->getAttributes()['timezone'] ?? null)
            : ($tenantId !== null ? ($this->memo['tenant|'.$tenantId] ??= (string) Tenant::query()->whereKey($tenantId)->value('timezone')) : null);

        return self::valid($zone) ? $zone : (string) config('app.timezone', 'UTC');
    }

    /**
     * A typed or uploaded attendance time as the moment it is, in the application timezone. A wall-clock time
     * ("2026-12-22 09:30") is read in the zone given (a time zone or an offset such as +05:30), else on the employee's
     * attendance clock for that day, else the organisation's. A Carbon, or a text with its own offset, is kept as it is.
     *
     * @return array{0: Carbon, 1: ?string} the moment, and the zone a wall-clock time was read in (null when none was needed)
     */
    public function moment(CarbonInterface|string $value, Employee|int|null $employee, ?string $zone = null): array
    {
        if ($value instanceof CarbonInterface) {
            return [Carbon::instance($value)->setTimezone(config('app.timezone')), null];
        }
        if (self::saysOffset($value)) {
            return [Carbon::parse($value)->setTimezone(config('app.timezone')), null];
        }
        $day = Carbon::parse($value, 'UTC')->toDateString();
        $zone = self::valid($zone) || self::isOffset($zone) ? $zone
            : ($employee !== null ? $this->forDay($employee, $day) : $this->organisation());

        return [Carbon::parse($value, $zone)->setTimezone(config('app.timezone')), $zone];
    }

    /** Forget what was worked out (a location, company, shift, position or the organisation changed). */
    public function forget(): void
    {
        $this->memo = [];
    }

    /** Whether a value is a time zone of the time-zone database (Asia/Kolkata). */
    public static function valid(mixed $zone): bool
    {
        self::$known ??= array_fill_keys(timezone_identifiers_list(), true);

        return is_string($zone) && $zone !== '' && isset(self::$known[$zone]);
    }

    /** Whether a time text carries its own offset or zone ("2026-12-22T04:00:00Z", "… +05:30"): read on two far-apart clocks it is the same moment. */
    public static function saysOffset(string $value): bool
    {
        try {
            return Carbon::parse($value, 'UTC')->equalTo(Carbon::parse($value, 'Pacific/Kiritimati'));
        } catch (Throwable) {
            return false;
        }
    }

    /** Whether a value is a UTC offset (+05:30), as devices give it. */
    public static function isOffset(mixed $zone): bool
    {
        return is_string($zone) && preg_match('/^[+-](0\d|1[0-4]):[0-5]\d$/', $zone) === 1;
    }

    private function resolve(Employee $employee, ?Shift $shift, Carbon $date): string
    {
        $position = $employee->positions()->with(['location', 'company'])->effectiveOn($date)->first();
        foreach ([$position?->location?->timezone, $shift?->timezone, $position?->company?->timezone] as $zone) {
            if (self::valid($zone)) {
                return $zone;
            }
        }

        return $this->organisation($employee->tenant_id !== null ? (int) $employee->tenant_id : null);
    }
}
