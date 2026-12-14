<?php

namespace App\Domain\Attendance\Contracts;

use App\Domain\Employment\Models\Employee;
use Illuminate\Support\Carbon;

/**
 * Boundary between Attendance and Leave: Attendance only asks "is there approved leave on this
 * day, and is it paid / half-day". Balances and approvals stay in the Leave domain.
 */
interface LeaveDayResolver
{
    public function approvedLeaveOn(Employee $employee, Carbon $date): ?LeaveDay;

    /**
     * The same answer for every day of a range, in one read (a monthly attendance upload checks a month at a time).
     *
     * @return array<string, LeaveDay> Y-m-d => the approved leave on that day; days without leave are absent
     */
    public function approvedLeaveBetween(Employee $employee, Carbon $from, Carbon $to): array;

    /**
     * HCM programme M5: whether taken leave spans the date without counting it (leave approved before half-day holidays
     * were counted as half days skipped the whole holiday). Such a day stays a whole holiday.
     */
    public function spansWithoutCounting(Employee $employee, Carbon $date): bool;

    /**
     * HCM programme: hourly leave on the date (approved; with $withPending also waiting for a decision). It is never a
     * leave day: approvedLeaveOn / approvedLeaveBetween leave it out. `minutes` is the time it excuses (the clock span when
     * it has times); start and end are "HH:MM" or null (hours only).
     *
     * @return list<array{leave_request_id: int, minutes: int, is_paid: bool, start_time: ?string, end_time: ?string, leave_type_code: ?string}>
     */
    public function hourlyLeaveOn(Employee $employee, Carbon $date, bool $withPending = false): array;
}
