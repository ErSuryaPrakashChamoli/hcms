<?php

use App\Domain\Attendance\Models\AttendanceArrear;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\Holiday;
use App\Domain\Attendance\Models\HolidayCalendar;
use App\Domain\Attendance\Models\HolidayCalendarRule;
use App\Domain\Attendance\Services\AttendanceProcessor;
use App\Domain\Attendance\Support\AttendanceDay;
use App\Domain\Attendance\Support\PaidDayTally;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveDayCounter;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Carbon;

require_once __DIR__.'/AttendanceTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| HCM programme M5 (audit C6): a half-day holiday is off for one half only. Before, attendance read it as a whole holiday:
| nobody coming in was paid the whole day, and every minute worked on it was holiday work. Now the working half is worked,
| taken as leave or absent, the holiday half is paid, leave charges only the working half, and payroll docks only an
| absent working half. Tuesday 20 October 2026 closes at lunch; the shift is 09:00–18:00 with an hour's break.
*/

beforeEach(function () {
    $this->travelTo('2026-11-03 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    syncComplianceRules();
    $this->company = payrollCompany();
    $this->employee = salariedEmployee(600000);
    assignSchedule($this->employee, weeklySchedule(generalShift()));
    $calendar = HolidayCalendar::create(['name' => 'India', 'code' => 'IN']);
    HolidayCalendarRule::create(['holiday_calendar_id' => $calendar->id, 'name' => 'All', 'conditions' => []]);
    $this->holiday = Holiday::create(['holiday_calendar_id' => $calendar->id, 'date' => '2026-10-20', 'name' => 'Diwali eve', 'type' => 'public', 'is_half_day' => true]);
    $this->processor = app(AttendanceProcessor::class);
});

function halfHoliday(): AttendanceRecord
{
    test()->processor->process(test()->employee, '2026-10-20');

    return AttendanceRecord::query()->where('employee_id', test()->employee->id)->whereDate('date', '2026-10-20')->sole();
}

function octoberLop(): float
{
    return app(PayrollCalculator::class)->calculate(test()->employee, PayrollPeriod::for(test()->company, 2026, 10))->lopDays;
}

function approvedLeave(string $from, string $to, array $dates): LeaveRequest
{
    $type = LeaveType::query()->where('category', '!=', 'unpaid')->where('is_paid', true)->orderBy('id')->firstOrFail();

    return LeaveRequest::create(['employee_id' => test()->employee->id, 'leave_type_id' => $type->id, 'from_date' => $from, 'to_date' => $to,
        'from_session' => 'full', 'to_session' => 'full', 'days' => array_sum(array_column($dates, 'days')), 'dates' => $dates, 'reason' => 'Family', 'status' => 'approved']);
}

it('pays the holiday half and docks only the working half when nobody comes in', function () {
    $day = halfHoliday();

    expect($day->status)->toBe('half_day')->and($day->holiday_name)->toBe('Diwali eve')
        ->and($day->calculation_basis['half_holiday'])->toBe('second_half')
        ->and($day->calculation_basis['half_statuses'])->toBe(['first_half' => 'absent', 'second_half' => 'holiday'])
        ->and(PaidDayTally::fromDays([AttendanceDay::fromRecord($day)]))->toMatchArray(['holiday' => 0.5, 'absent' => 0.5, 'present' => 0.0, 'paid_days' => 0.5])
        ->and(octoberLop())->toBe(0.5);
});

it('counts the working half as worked, without lateness or holiday work, and the half off as holiday', function () {
    punch($this->employee, '2026-10-20 09:05:00', 'in');
    punch($this->employee, '2026-10-20 14:00:00', 'out');
    $day = halfHoliday();

    expect($day->status)->toBe('present')->and($day->late_minutes)->toBe(0)
        ->and($day->exceptions ?? [])->not->toContain('holiday_work')
        ->and($day->calculation_basis['half_statuses'])->toBe(['first_half' => 'present', 'second_half' => 'holiday'])
        ->and(PaidDayTally::fromDays([AttendanceDay::fromRecord($day)]))->toMatchArray(['holiday' => 0.5, 'present' => 0.5, 'absent' => 0.0, 'paid_days' => 1.0])
        ->and(PaidDayTally::minutes([$day]))->toMatchArray(['holiday_minutes' => 0, 'working_minutes' => (int) $day->worked_minutes])
        ->and(octoberLop())->toBe(0.0);
});

it('expects the second half when the first half is off, and measures lateness from the middle of the shift', function () {
    $this->holiday->update(['half_day_session' => 'first_half']);
    punch($this->employee, '2026-10-20 13:30:00', 'in');
    punch($this->employee, '2026-10-20 18:00:00', 'out');
    $day = halfHoliday();

    expect($day->status)->toBe('present')->and($day->late_minutes)->toBe(0)
        ->and($day->calculation_basis['half_statuses'])->toBe(['first_half' => 'holiday', 'second_half' => 'present']);
});

it('charges leave for the working half only, and leave covering it leaves nothing unpaid', function () {
    $counter = app(LeaveDayCounter::class);
    $span = $counter->dates($this->employee, Carbon::parse('2026-10-19'), Carbon::parse('2026-10-21'));
    expect(collect($span)->firstWhere('date', '2026-10-20'))->toBe(['date' => '2026-10-20', 'session' => 'first_half', 'days' => 0.5])
        ->and($counter->total($span))->toBe(2.5)
        // Only the half that is off asked for: nothing to charge. The working half alone: half a day.
        ->and($counter->dates($this->employee, Carbon::parse('2026-10-20'), Carbon::parse('2026-10-20'), 'second_half', 'second_half'))->toBe([])
        ->and($counter->total($counter->dates($this->employee, Carbon::parse('2026-10-20'), Carbon::parse('2026-10-20'), 'first_half', 'first_half')))->toBe(0.5);

    approvedLeave('2026-10-19', '2026-10-21', $span);
    $day = halfHoliday();

    expect($day->status)->toBe('leave')->and((bool) $day->is_half_day_leave)->toBeTrue()
        ->and($day->calculation_basis['half_statuses'])->toBe(['first_half' => 'leave', 'second_half' => 'holiday'])
        ->and(PaidDayTally::fromDays([AttendanceDay::fromRecord($day)]))->toMatchArray(['holiday' => 0.5, 'paid_leave' => 0.5, 'absent' => 0.0, 'paid_days' => 1.0])
        ->and(AttendanceDay::paidQuantity('leave', true, [], true))->toBe(1.0)
        ->and(octoberLop())->toBe(0.0);
});

it('keeps the whole holiday for leave approved before half days were counted, when the organisation switches it off, and for finalised days', function () {
    // Leave approved earlier skipped the holiday altogether: the day stays a holiday.
    approvedLeave('2026-10-19', '2026-10-21', [['date' => '2026-10-19', 'session' => 'full', 'days' => 1.0], ['date' => '2026-10-21', 'session' => 'full', 'days' => 1.0]]);
    expect(halfHoliday()->status)->toBe('holiday');
    LeaveRequest::query()->delete();

    app(SettingsRepository::class)->set('attendance.half_day_holidays', false, 'Kept as whole holidays');
    expect(halfHoliday()->status)->toBe('holiday')->and(octoberLop())->toBe(0.0)
        ->and(app(LeaveDayCounter::class)->total(app(LeaveDayCounter::class)->dates($this->employee, Carbon::parse('2026-10-19'), Carbon::parse('2026-10-21'))))->toBe(2.0);

    // A holiday already paid in a finalised month gives no arrear when the rule is switched on afterwards.
    AttendanceRecord::query()->whereDate('date', '2026-10-20')->update(['is_locked' => true]);
    app(SettingsRepository::class)->set('attendance.allow_corrections_after_lock', true, 'Arrears');
    app(SettingsRepository::class)->set('attendance.half_day_holidays', true, 'Half days');
    halfHoliday();
    expect(AttendanceArrear::query()->where('employee_id', $this->employee->id)->count())->toBe(0);
});
