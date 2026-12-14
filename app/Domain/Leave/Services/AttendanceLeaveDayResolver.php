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
                if ($date !== null && $date >= $from->toDateString() && $date <= $to->toDateString()) {
                    $days[$date] ??= new LeaveDay($leave->id, $entry['session'] ?? 'full', (bool) $leave->leaveType?->is_paid, $leave->leaveType?->code);
                }
            }
        }
        ksort($days);

        return $days;
    }
}
