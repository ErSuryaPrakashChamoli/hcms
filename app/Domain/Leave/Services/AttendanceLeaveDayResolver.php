<?php

namespace App\Domain\Leave\Services;

use App\Domain\Attendance\Contracts\LeaveDay;
use App\Domain\Attendance\Contracts\LeaveDayResolver;
use App\Domain\Employment\Models\Employee;
use App\Domain\Leave\Models\LeaveRequest;
use Illuminate\Support\Carbon;

/** Leave-side implementation of the Attendance leave contract. */
final class AttendanceLeaveDayResolver implements LeaveDayResolver
{
    public function approvedLeaveOn(Employee $employee, Carbon $date): ?LeaveDay
    {
        // Resolved lazily: Leaves itself depends on the attendance processor (container cycle otherwise).
        $leave = app(Leaves::class)->approvedOn($employee, $date);

        if ($leave === null) {
            return null;
        }

        return new LeaveDay($leave->id, $leave->sessionOn($date->toDateString()) ?? 'full', (bool) $leave->leaveType?->is_paid, $leave->leaveType?->code);
    }

    public function spansWithoutCounting(Employee $employee, Carbon $date): bool
    {
        return LeaveRequest::query()->where('employee_id', $employee->id)->whereIn('status', LeaveRequest::TAKEN)
            ->whereDate('from_date', '<=', $date->toDateString())->whereDate('to_date', '>=', $date->toDateString())
            ->get(['id', 'dates'])->contains(fn (LeaveRequest $r) => $r->sessionOn($date->toDateString()) === null);
    }

    public function approvedLeaveBetween(Employee $employee, Carbon $from, Carbon $to): array
    {
        $days = [];
        foreach (app(Leaves::class)->approvedBetween($employee, $from, $to) as $leave) {
            foreach ($leave->dates ?? [] as $entry) {
                $date = $entry['date'] ?? null;
                // HCM programme: hourly leave is not a leave day (see hourlyLeaveOn).
                if ($date !== null && $date >= $from->toDateString() && $date <= $to->toDateString() && ($entry['session'] ?? 'full') !== LeaveRequest::HOURS) {
                    $days[$date] ??= new LeaveDay($leave->id, $entry['session'] ?? 'full', (bool) $leave->leaveType?->is_paid, $leave->leaveType?->code);
                }
            }
        }
        ksort($days);

        return $days;
    }

    public function hourlyLeaveOn(Employee $employee, Carbon $date, bool $withPending = false): array
    {
        return app(Leaves::class)->hourlyOn($employee, $date, $withPending)->map(function (LeaveRequest $leave) {
            $entry = $leave->hourlyEntry() ?? [];
            [$start, $end] = [$entry['start_time'] ?? null, $entry['end_time'] ?? null];
            $minutes = (int) ($entry['minutes'] ?? round((float) $leave->days * 60));
            // The clock span is excused (a fixed unpaid break inside it is not debited but is still time away).
            if ($start !== null && $end !== null) {
                $span = self::minuteOf($end) - self::minuteOf($start);
                $minutes = $span > 0 ? $span : $span + 1440;
            }

            return ['leave_request_id' => (int) $leave->id, 'minutes' => $minutes, 'is_paid' => (bool) $leave->leaveType?->is_paid && $leave->leaveType?->category !== 'unpaid',
                'start_time' => $start, 'end_time' => $end, 'leave_type_code' => $leave->leaveType?->code];
        })->values()->all();
    }

    private static function minuteOf(string $time): int
    {
        [$h, $m] = array_map('intval', array_pad(explode(':', $time), 2, '0'));

        return $h * 60 + $m;
    }
}
