<?php

use App\Domain\Attendance\Contracts\LeaveDayResolver;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\ShiftBreak;
use App\Domain\Attendance\Services\AttendanceProcessor;
use App\Domain\Attendance\Services\TimeOfficeRequests;
use App\Domain\Attendance\Support\AttendanceDay;
use App\Domain\Experience\RequestTypes\LeaveRequestType;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAccrual;
use App\Domain\Leave\Services\LeaveAdjustments;
use App\Domain\Leave\Services\LeaveBalances;
use App\Domain\Leave\Services\LeaveOutput;
use App\Domain\Leave\Services\Leaves;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Filament\Resources\LeaveBalances\Pages\ListLeaveBalances;
use App\Filament\Resources\LeaveRequests\Pages\ListLeaveRequests;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

require_once __DIR__.'/LeaveTestHelpers.php';
require_once __DIR__.'/../Attendance/AttendanceTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/* HCM programme: hourly leave — requested in hours on one date, balance in hours, excused in attendance, paid or not in payroll. */

beforeEach(function () {
    $this->travelTo('2026-09-28 09:00:00'); // Monday
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->hourly = LeaveType::query()->create(['name' => 'Hourly leave', 'code' => 'HRL', 'category' => 'paid', 'unit' => 'hours', 'is_paid' => true, 'allow_half_day' => false,
        'min_request_units' => 1, 'max_request_units' => 4, 'status' => 'active', 'colour' => '#0ea5e9']);
    $this->unpaid = LeaveType::query()->create(['name' => 'Unpaid hours', 'code' => 'UHL', 'category' => 'unpaid', 'unit' => 'hours', 'is_paid' => false, 'allow_half_day' => false,
        'status' => 'active', 'colour' => '#64748b']);
    leavePolicy(['EL' => ['days' => 24, 'accrual_frequency' => 'annual'], 'HRL' => ['days' => 16, 'accrual_frequency' => 'annual', 'encashment_allowed' => true, 'max_encash_days' => 10]]);
    $this->el = LeaveType::query()->where('code', 'EL')->first();
    // 09:00–18:00, one hour's break; a full day is 7 worked hours; arriving over an hour late makes the first half absent.
    $this->shift = generalShift(['full_day_minutes' => 420, 'absent_first_half_after' => 60]);
    $this->schedule = weeklySchedule($this->shift);
    $this->employee = employeeWithUser(null, ['leave.apply', 'task.view']);
    forceLifecycle($this->employee, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    assignSchedule($this->employee, $this->schedule);
    app(LeaveAccrual::class)->accrue($this->employee);
    $this->leaves = app(Leaves::class);
    $this->hours = fn (string $date, string $start, string $end, ?LeaveType $type = null, string $reason = 'Errand') => $this->leaves->request($this->employee->fresh(), $type ?? $this->hourly, $date, $date, $reason, startTime: $start, endTime: $end);
});

function hlDay($employee, string $date): ?AttendanceRecord
{
    return AttendanceRecord::query()->where('employee_id', $employee->id)->whereDate('date', $date)->first();
}

it('requests hourly leave for one date inside the shift, in quarter hours, within the type limits', function () {
    $request = ($this->hours)('2026-09-30', '14:00', '16:00');
    expect($request->status)->toBe('pending')->and((float) $request->days)->toBe(2.0)
        ->and($request->from_session)->toBe('hours')->and($request->isHourly())->toBeTrue()
        ->and($request->dates)->toBe([['date' => '2026-09-30', 'session' => 'hours', 'days' => 2, 'minutes' => 120, 'start_time' => '14:00', 'end_time' => '16:00']])
        ->and($request->quantityLabel())->toBe('2 h · 14:00–16:00')
        ->and($request->auditLabel())->toEndWith('(2.00 h)');

    $refused = [
        ['2026-09-30', '2026-10-01', '10:00', '11:00', 'Hourly leave is for one day.'],
        ['2026-10-03', '2026-10-03', '10:00', '11:00', 'There is no shift on 03 Oct 2026.'],
        ['2026-10-01', '2026-10-01', '08:00', '10:00', 'Choose times within your shift on 01 Oct 2026 (09:00–18:00).'],
        ['2026-10-01', '2026-10-01', '17:00', '19:00', 'Choose times within your shift'],
        ['2026-10-01', '2026-10-01', '11:00', '10:00', 'The end time must be after the start time.'],
        ['2026-10-01', '2026-10-01', '09:00', '09:30', 'Hourly leave must be requested for at least 1 hour(s).'],
        ['2026-10-01', '2026-10-01', '09:00', '14:00', 'Hourly leave can be requested for at most 4 hour(s) at a time.'],
        ['2026-10-01', '2026-10-01', '09:00', '10:10', 'Hourly leave is taken in steps of 15 minutes.'],
        ['2026-10-01', '2026-10-01', '', '10:00', 'Give the start and end time.'],
    ];
    foreach ($refused as [$from, $to, $start, $end, $message]) {
        expect(fn () => $this->leaves->request($this->employee, $this->hourly, $from, $to, 'x', startTime: $start, endTime: $end))->toThrow(RuntimeException::class, $message);
    }
    expect(fn () => $this->leaves->request($this->employee, $this->hourly, '2026-10-01', '2026-10-01', 'x'))->toThrow(RuntimeException::class, 'Give the start and end time.');

    // Hours alone (no times): no more than the shift's working time.
    expect(fn () => $this->leaves->request($this->employee, $this->hourly, '2026-10-01', '2026-10-01', 'x', hours: 9))->toThrow(RuntimeException::class, 'Hourly leave can be at most 8 h on 01 Oct 2026.');
    $untimed = $this->leaves->request($this->employee, $this->hourly, '2026-10-02', '2026-10-02', 'Hours only', hours: 1.5);
    expect((float) $untimed->days)->toBe(1.5)->and($untimed->timesLabel())->toBeNull()
        ->and(fn () => ($this->hours)('2026-10-02', '17:00', '18:00'))->toThrow(RuntimeException::class, 'Leave already exists for 2026-10-02 at that time.');

    // A fixed unpaid break inside the span is not debited.
    ShiftBreak::create(['shift_id' => $this->shift->id, 'name' => 'Lunch', 'starts_at' => '13:00:00', 'ends_at' => '14:00:00', 'duration_minutes' => 60, 'is_paid' => false, 'sort_order' => 1]);
    $lunch = ($this->hours)('2026-10-05', '12:00', '15:00');
    expect((float) $lunch->days)->toBe(2.0)->and($lunch->dates[0]['minutes'])->toBe(120);
});

it('refuses hourly leave over other leave or short leave at the same time, and short leave over hourly leave', function () {
    ($this->hours)('2026-09-30', '14:00', '16:00');
    expect(fn () => ($this->hours)('2026-09-30', '15:00', '17:00'))->toThrow(RuntimeException::class, 'Leave already exists for 2026-09-30 at that time.');
    expect(($this->hours)('2026-09-30', '16:00', '17:00')->status)->toBe('pending'); // back to back is fine

    // A leave day and hourly leave never share a date, either way round.
    expect(fn () => $this->leaves->request($this->employee, $this->el, '2026-09-30', '2026-09-30', 'Day'))->toThrow(RuntimeException::class, 'Leave already exists for 2026-09-30.');
    $this->leaves->request($this->employee, $this->el, '2026-10-01', '2026-10-01', 'Day', 'first_half', 'first_half');
    expect(fn () => ($this->hours)('2026-10-01', '16:00', '17:00'))->toThrow(RuntimeException::class, 'Leave already exists for 2026-10-01.');

    $timeOffice = app(TimeOfficeRequests::class);
    $timeOffice->request($this->employee, 'short_leave', ['from_date' => '2026-10-02', 'start_time' => '10:00', 'end_time' => '11:00'], 'Bank');
    expect(fn () => ($this->hours)('2026-10-02', '10:30', '12:00'))->toThrow(RuntimeException::class, 'A short leave already covers that time.');
    expect(($this->hours)('2026-10-02', '11:00', '12:00')->status)->toBe('pending');

    ($this->hours)('2026-10-05', '14:00', '16:00');
    expect(fn () => $timeOffice->request($this->employee, 'short_leave', ['from_date' => '2026-10-05', 'start_time' => '15:00', 'end_time' => '16:00'], 'Again'))
        ->toThrow(RuntimeException::class, 'Leave already covers that time.');
});

it('holds the balance in hours: reserved while pending, debited on approval, given back on cancellation, refused beyond it', function () {
    $balance = fn () => app(LeaveBalances::class)->recompute($this->employee, $this->hourly, 2026);
    expect((float) $balance()->closing)->toBe(16.0);

    $request = ($this->hours)('2026-09-22', '14:00', '16:30');
    expect((float) $balance()->pending)->toBe(2.5)->and($balance()->available())->toBe(13.5);

    $this->leaves->approve($request, 'Fine', $this->hr);
    $usage = LeaveLedgerEntry::query()->where('reference_id', $request->id)->where('type', 'usage')->sole();
    expect((float) $usage->days)->toBe(-2.5)->and((float) $balance()->used)->toBe(2.5)->and((float) $balance()->closing)->toBe(13.5)
        ->and((float) $balance()->pending)->toBe(0.0);

    $this->leaves->cancel($request->fresh(), 'Plans changed', $this->hr);
    expect($request->fresh()->status)->toBe('cancelled')
        ->and((float) LeaveLedgerEntry::query()->where('reference_id', $request->id)->where('type', 'reversal')->sole()->days)->toBe(2.5)
        ->and((float) $balance()->closing)->toBe(16.0);

    foreach (['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08'] as $date) {
        ($this->hours)($date, '09:00', '13:00');
    }
    expect(fn () => ($this->hours)('2026-10-09', '09:00', '10:00'))->toThrow(RuntimeException::class, 'Insufficient Hourly leave balance: 0 h available, 1 h requested.');

    // Hours cannot be encashed (encashment is paid per day).
    $this->hourly->update(['is_encashable' => true]);
    expect(fn () => app(LeaveAdjustments::class)->requestEncashment($this->employee, $this->hourly->fresh(), 2))->toThrow(RuntimeException::class, 'Hourly leave cannot be encashed.');

    // The day types keep days (times are ignored).
    $this->leaves->request($this->employee, $this->el, '2026-10-12', '2026-10-12', 'x', startTime: '09:00', endTime: '10:00');
    $day = LeaveRequest::query()->where('leave_type_id', $this->el->id)->sole();
    expect((float) $day->days)->toBe(1.0)->and($day->from_session)->toBe('full')->and($day->isHourly())->toBeFalse()
        ->and($day->dates)->toBe([['date' => '2026-10-12', 'session' => 'full', 'days' => 1]])->and($day->auditLabel())->toEndWith('(1.00 d)');
});

it('shows hours in approvals, My work, the request form and the balances', function () {
    $request = ($this->hours)('2026-09-30', '14:00', '16:00');

    $item = app(ApprovalCenter::class)->pending($this->hr)->first(fn ($i) => $i->id === 'leave:'.$request->id);
    expect($item?->title)->toBe('Hourly leave · 2 h · 14:00–16:00')
        ->and(app(LeaveRequestType::class)->summary($request->fresh('leaveType'))['detail'])->toStartWith('2 h · 14:00–16:00');

    Livewire::test(ListLeaveRequests::class)
        ->mountAction('applyOnBehalf')
        ->fillForm(['employee_id' => $this->employee->id])
        ->fillForm(['leave_type_id' => $this->hourly->id, 'from_date' => '2026-10-13', 'start_time' => '10:00', 'end_time' => '12:00', 'reason' => 'Bank'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Leave requested: 2 h · 10:00–12:00');
    $bank = LeaveRequest::query()->where('reason', 'Bank')->sole();
    expect($bank->from_session)->toBe('hours')->and($bank->to_date->toDateString())->toBe('2026-10-13')->and((float) $bank->days)->toBe(2.0);

    $this->leaves->approve($request, 'Fine', $this->hr);
    Livewire::test(ListLeaveBalances::class)->assertSee('14 h')->assertSee('24')->assertDontSee('24.0');
});

it('excuses approved hourly leave in attendance like short leave, and leaves days without it alone', function () {
    $processor = app(AttendanceProcessor::class);
    // Came at 11:00: late, short of the full day, first half absent by the shift's rule.
    punch($this->employee, '2026-09-22 11:00:00', 'in');
    punch($this->employee, '2026-09-22 18:00:00', 'out');
    // A full day elsewhere, processed before and after.
    punch($this->employee, '2026-09-23 09:00:00', 'in');
    punch($this->employee, '2026-09-23 18:00:00', 'out');
    $before = $processor->process($this->employee, '2026-09-22');
    $untouched = $processor->process($this->employee, '2026-09-23')->only(['status', 'worked_minutes', 'late_minutes', 'early_leave_minutes', 'exceptions', 'calculation_basis']);
    expect($before->status)->toBe('half_day')->and($before->late_minutes)->toBe(120)->and($before->exceptions)->toContain('late');

    $request = ($this->hours)('2026-09-22', '09:00', '11:00', reason: 'Doctor');
    expect(hlDay($this->employee, '2026-09-22')->status)->toBe('half_day'); // pending leave excuses nothing
    $this->leaves->approve($request, 'Fine', $this->hr);

    $day = hlDay($this->employee, '2026-09-22');
    expect($day->status)->toBe('present')->and($day->late_minutes)->toBe(0)->and($day->exceptions)->toBeNull()
        ->and($day->leave_request_id)->toBeNull()->and($day->is_half_day_leave)->toBeFalse()
        ->and($day->calculation_basis)->toMatchArray(['hourly_leave_minutes' => 120, 'hourly_leave_request_ids' => [$request->id]])
        ->and(app(LeaveDayResolver::class)->approvedLeaveOn($this->employee, Carbon::parse('2026-09-22')))->toBeNull()
        ->and(app(LeaveDayResolver::class)->approvedLeaveBetween($this->employee, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30')))->toBe([]);

    // Hourly leave on a day worked in full keeps it a worked day.
    $this->leaves->approve(($this->hours)('2026-09-23', '16:00', '18:00'), 'Fine', $this->hr);
    expect(hlDay($this->employee, '2026-09-23'))->status->toBe('present')->early_leave_minutes->toBe(0);

    // Cancelling gives the day back as it was.
    $this->leaves->cancel($request->fresh(), 'Came anyway', $this->hr);
    expect(hlDay($this->employee, '2026-09-22'))->status->toBe('half_day')->late_minutes->toBe(120);

    // A day without hourly leave is processed exactly as before.
    punch($this->employee, '2026-09-24 09:00:00', 'in');
    punch($this->employee, '2026-09-24 18:00:00', 'out');
    expect($processor->process($this->employee, '2026-09-24')->only(['status', 'worked_minutes', 'late_minutes', 'early_leave_minutes', 'exceptions', 'calculation_basis']))
        ->toMatchArray(['status' => $untouched['status'], 'worked_minutes' => $untouched['worked_minutes'], 'late_minutes' => 0, 'early_leave_minutes' => 0, 'exceptions' => $untouched['exceptions']])
        ->and(array_keys($processor->process($this->employee, '2026-09-24')->calculation_basis))->not->toContain('hourly_leave_minutes', 'unpaid_leave_minutes', 'hourly_leave_request_ids');
});

it('costs no pay for paid hourly leave; unpaid hourly leave costs pay only through the shift short-hours rule and is recorded', function () {
    syncComplianceRules();
    $company = payrollCompany();
    $employee = salariedEmployee(600000);
    assignSchedule($employee, $this->schedule);
    $hours = fn (LeaveType $type, string $date, string $start, string $end) => $this->leaves->approve($this->leaves->request($employee->fresh(), $type, $date, $date, 'x', startTime: $start, endTime: $end), 'ok', $this->hr);
    app(LeaveAccrual::class)->accrue($employee);

    foreach (['2026-09-22' => '16:00', '2026-09-23' => '16:00', '2026-09-24' => '17:00'] as $date => $out) {
        punch($employee, "{$date} 09:00:00", 'in');
        punch($employee, "{$date} {$out}:00", 'out');
    }
    // Without leave, leaving at 16:00 (6 worked hours) is a half day under the 7-hour full day.
    expect(app(AttendanceProcessor::class)->process($employee, '2026-09-22')->status)->toBe('half_day');

    $hours($this->hourly, '2026-09-22', '16:00', '18:00'); // paid: excused, full day lowered
    $hours($this->unpaid, '2026-09-23', '16:00', '18:00'); // unpaid: 6 worked hours stay a half day (the shift's rule)
    $hours($this->unpaid, '2026-09-24', '17:00', '18:00'); // unpaid: 7 worked hours are a full day, pay unchanged

    expect(hlDay($employee, '2026-09-22'))->status->toBe('present')->exceptions->toBeNull()
        ->and(hlDay($employee, '2026-09-23'))->status->toBe('half_day')->early_leave_minutes->toBe(0)
        ->and(hlDay($employee, '2026-09-24'))->status->toBe('present')->exceptions->toBeNull()
        ->and(hlDay($employee, '2026-09-24')->calculation_basis)->toMatchArray(['unpaid_leave_minutes' => 60])
        ->and(AttendanceDay::fromRecord(hlDay($employee, '2026-09-24'))->adjustments)->toMatchArray(['unpaid_leave_minutes' => 60])
        ->and(AttendanceDay::fromRecord(hlDay($employee, '2026-09-22'))->adjustments)->toMatchArray(['hourly_leave_minutes' => 120]);

    // No loss-of-pay day comes from hourly leave itself.
    expect(app(LeaveOutput::class)->unpaidDays($employee, '2026-09-01', '2026-09-30'))->toBe([])
        ->and(app(LeaveOutput::class)->forEmployee($employee, '2026-09-01', '2026-09-30')['UHL'])->toMatchArray(['unit' => 'hours', 'unpaid_days' => 3.0]);

    $c = app(PayrollCalculator::class)->calculate($employee, PayrollPeriod::for($company, 2026, 9));
    expect($c->inputs['lop_by_date'])->toBe(['2026-09-23' => 0.5])
        ->and($c->inputs['attendance']['unpaid_leave_minutes'])->toBe(180);
});

it('leaves day-unit leave as it was', function () {
    $request = $this->leaves->request($this->employee, $this->el, '2026-09-22', '2026-09-23', 'Trip');
    expect($request->from_session)->toBe('full')->and((float) $request->days)->toBe(2.0)
        ->and(collect($request->dates)->pluck('session')->all())->toBe(['full', 'full']);
    $this->leaves->approve($request, 'Fine', $this->hr);

    expect(hlDay($this->employee, '2026-09-22'))->status->toBe('leave')->leave_request_id->toBe($request->id)
        ->and(app(LeaveDayResolver::class)->approvedLeaveOn($this->employee, Carbon::parse('2026-09-22'))?->session)->toBe('full')
        ->and(app(LeaveDayResolver::class)->hourlyLeaveOn($this->employee, Carbon::parse('2026-09-22')))->toBe([])
        ->and((float) LeaveBalance::query()->where('employee_id', $this->employee->id)->where('leave_type_id', $this->el->id)->sole()->used)->toBe(2.0)
        ->and(app(LeaveRequestType::class)->summary($request->fresh('leaveType'))['detail'])->toStartWith('2 day(s)');
});
