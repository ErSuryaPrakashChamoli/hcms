<?php

use App\Domain\Attendance\Models\WorkSchedule;
use App\Domain\Attendance\Services\ScheduleAssignments;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Services\CompensationChanges;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Employment\Services\JoiningDateCorrections;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAccrual;
use App\Domain\Leave\Services\LeaveBalances;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Models\EmployeeTimelineEntry;
use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\SalaryArrears;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';
require_once __DIR__.'/../Leave/LeaveTestHelpers.php';

/*
| Owner, 2026-12-30: "Correct joining date" for someone who has already joined (an upcoming joiner's date moves through
| "Change joining date" / "Mark as joined").
*/

beforeEach(function () {
    $this->travelTo('2026-12-20 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    $this->company = payrollCompany();
    $this->service = app(JoiningDateCorrections::class);
    $this->manager = jdcHire('Mohan', '2025-01-01');
});

function jdcHire(string $first, string $joining, ?Employee $manager = null): Employee
{
    return app(HireEmployeeAction::class)->handle(['first_name' => $first, 'last_name' => 'Lal'], ['joining_date' => $joining, 'probation_end_date' => now()->parse($joining)->addMonthsNoOverflow(6)->toDateString()],
        ['company_id' => test()->company->id], $manager?->id);
}

function jdcAccrued(Employee $employee, string $code): float
{
    return (float) app(LeaveBalances::class)->balance($employee, LeaveType::query()->where('code', $code)->sole(), 2026)->accrued;
}

it('moves the date with the probation, position, reporting line and work schedule, and says so', function () {
    $employee = jdcHire('Asha', '2026-12-10', $this->manager);
    $schedule = WorkSchedule::create(['name' => 'Five days', 'code' => 'JDC5', 'pattern' => [], 'effective_from' => '2020-01-01', 'status' => 'active']);
    app(ScheduleAssignments::class)->assign($employee, $schedule, '2026-12-10', 'Joining', $this->hr);

    $preview = $this->service->preview($employee, '2026-12-01', $this->hr);
    expect($preview['refusal'])->toBeNull()
        ->and($preview['moves'])->toBe(['Position', 'Reporting line', 'Work schedule'])
        ->and($preview['probation']->toDateString())->toBe('2027-06-01')
        ->and($preview['todo'])->toBe(['Check attendance for 1 Dec 2026 to 9 Dec 2026.'])
        ->and($employee->fresh()->joining_date->toDateString())->toBe('2026-12-10');

    $this->service->correct($employee, '2026-12-01', 'Joined on the 1st', $this->hr);

    $employee->refresh();
    expect($employee->joining_date->toDateString())->toBe('2026-12-01')
        ->and($employee->probation_end_date->toDateString())->toBe('2027-06-01')
        ->and($employee->lifecycle_state)->toBe(LifecycleState::Probation)
        ->and(EmployeePosition::query()->where('employee_id', $employee->id)->sole()->effective_from->toDateString())->toBe('2026-12-01')
        ->and(ReportingRelationship::query()->where('employee_id', $employee->id)->sole()->effective_from->toDateString())->toBe('2026-12-01')
        ->and($employee->scheduleAssignments()->sole()->effective_from->toDateString())->toBe('2026-12-01')
        ->and(EmployeeTimelineEntry::query()->where('employee_id', $employee->id)->where('title', 'Joining date corrected')->sole()->description)->toContain('10 Dec 2026 → 01 Dec 2026')->toContain('Joined on the 1st')
        ->and(AuditEvent::query()->where('reason', 'Joined on the 1st')->count())->toBeGreaterThanOrEqual(4);
});

it('moves only the first position when a transfer followed, and refuses dates that cannot be', function () {
    $employee = jdcHire('Asha', '2026-11-10');
    $first = EmployeePosition::query()->where('employee_id', $employee->id)->sole();
    $first->update(['effective_to' => '2026-11-30']);
    $second = $first->replicate()->fill(['effective_from' => '2026-12-01', 'effective_to' => null]);
    $second->save();

    foreach (['2026-11-10' => 'already the joining date', '2026-12-21' => 'in the future', '2026-12-05' => 'first position ended'] as $date => $message) {
        expect(fn () => $this->service->correct($employee, $date, 'x', $this->hr))->toThrow(RuntimeException::class, $message);
    }
    expect(fn () => $this->service->correct($employee, '2026-11-02', ' ', $this->hr))->toThrow(RuntimeException::class, 'reason');

    $this->service->correct($employee, '2026-11-02', 'Papers say the 2nd', $this->hr);
    expect($first->fresh()->effective_from->toDateString())->toBe('2026-11-02')
        ->and($second->fresh()->effective_from->toDateString())->toBe('2026-12-01');

    $employee->forceFill(['confirmation_date' => '2026-11-15'])->saveQuietly();
    expect($this->service->dateRefusal($employee->fresh(), now()->parse('2026-11-20')))->toContain('confirmed');
});

it('is for people who have joined, by someone else with the lifecycle right', function () {
    $employee = jdcHire('Asha', '2026-12-10');
    $joiner = jdcHire('Ravi', '2026-12-28');
    $viewer = tenantUser($this->tenant, ['employee.view', 'employee.update']);

    expect($this->service->refusal($this->hr, $employee))->toBeNull()
        ->and($this->service->refusal($viewer, $employee))->toContain('lifecycle right')
        ->and($this->service->refusal($this->hr, $joiner))->toContain('has joined')
        ->and(fn () => $this->service->correct($employee, '2026-12-01', 'x', $viewer))->toThrow(RuntimeException::class, 'lifecycle right');
    $employee->forceFill(['user_id' => $this->hr->id])->saveQuietly();
    expect($this->service->refusal($this->hr, $employee))->toContain('your own');
});

it('brings leave credits to what the policy gives from the new date, both ways and more than once', function () {
    leavePolicy(['EL' => ['days' => 24, 'accrual_frequency' => 'monthly', 'joiner_credit' => 'proportionate'], 'CL' => ['days' => 12, 'accrual_frequency' => 'annual', 'prorate_on_join' => true]]);
    $employee = jdcHire('Asha', '2026-12-16');
    app(LeaveAccrual::class)->accrue($employee);
    expect(jdcAccrued($employee, 'EL'))->toBe(1.03)->and(jdcAccrued($employee, 'CL'))->toBe(1.0);

    foreach (['2026-11-01' => [4.0, 2.0], '2026-12-16' => [1.03, 1.0], '2026-10-01' => [6.0, 3.0]] as $date => [$el, $cl]) {
        $before = [jdcAccrued($employee, 'EL'), jdcAccrued($employee, 'CL')];
        $said = collect($this->service->preview($employee, $date, $this->hr)['leave'])->pluck('days', 'code');
        $employee = $this->service->correct($employee, $date, 'Corrected', $this->hr)['employee'];
        expect(jdcAccrued($employee, 'EL'))->toBe($el)->and(jdcAccrued($employee, 'CL'))->toBe($cl)
            ->and($said['EL'])->toBe(round($el - $before[0], 2))->and($said['CL'])->toBe(round($cl - $before[1], 2));
    }
    // The nightly accrual finds nothing left to do.
    expect(app(LeaveAccrual::class)->accrue($employee))->toBe(0);
});

it('leaves credits that are not the policy\'s own to HR', function () {
    leavePolicy(['EL' => ['days' => 24, 'accrual_frequency' => 'monthly', 'joiner_credit' => 'proportionate']]);
    $employee = jdcHire('Asha', '2026-12-16');
    app(LeaveAccrual::class)->accrue($employee);
    LeaveLedgerEntry::query()->where('employee_id', $employee->id)->toBase()->update(['days' => 1.5]);

    $preview = $this->service->preview($employee, '2026-12-01', $this->hr);
    expect($preview['leave'][0]['check'])->toBeTrue()
        ->and(implode(' ', $preview['todo']))->toContain('credits on file differ from the policy');
    $this->service->correct($employee, '2026-12-01', 'Corrected', $this->hr);
    expect(LeaveLedgerEntry::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

it('asks for the same salary from the new date, and the closed month is then paid as arrears', function () {
    $this->travelTo('2026-11-28 09:00:00');
    compensate($this->manager, 600000, '2025-01-01');
    $employee = jdcHire('Asha', '2026-11-16');
    compensate($employee, 600000, '2026-11-16');
    $checker = tenantUser($this->tenant, ['payroll.*', 'employee.*']);
    $runs = app(PayrollRuns::class);
    $run = $runs->finalize($runs->approve($runs->validate($runs->calculate($runs->open($this->company, 2026, 11))), $checker), $checker);
    $paid = (float) PayrollEntry::query()->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->sole()->net_pay;
    $this->travelTo('2026-12-20 09:00:00');

    $preview = $this->service->preview($employee, '2026-11-01', $this->hr);
    expect($preview['salary'])->not->toBeNull()->and($preview['salary_refusal'])->toBeNull()
        ->and($preview['todo'][0])->toContain('Nov 2026 payroll is closed')->toContain('asked whether to pay arrears');

    $result = $this->service->correct($employee, '2026-11-01', 'Joined on the 1st', $this->hr, withSalary: true);
    $change = $result['salary'];
    expect($change)->toBeInstanceOf(CompensationChange::class)
        ->and($change->status)->toBe('submitted')
        ->and((float) $change->ctc_annual)->toBe(600000.0)
        ->and(EmployeeSalaryAssignment::query()->where('employee_id', $employee->id)->count())->toBe(1)
        ->and(PayrollAdjustment::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $actors = compensationActors();
    $changes = app(CompensationChanges::class);
    $changes->review($change, $actors['reviewer']);
    $changes->approve($change, $actors['approver']);
    expect(fn () => $changes->schedule($change->refresh(), $actors['executor']))->toThrow(RuntimeException::class, 'Choose whether to pay the difference as arrears');
    $changes->schedule($change->refresh(), $actors['executor'], true);

    $rows = EmployeeSalaryAssignment::query()->where('employee_id', $employee->id)->active()->orderBy('effective_from')->get();
    $basic = PayrollAdjustment::query()->where('employee_id', $employee->id)->where('source_type', SalaryArrears::SOURCE)->where('name', 'Basic arrear Nov 2026')->sole();
    expect($rows->map(fn ($r) => $r->effective_from->toDateString().'/'.$r->effective_to?->toDateString())->all())->toBe(['2026-11-01/2026-11-15', '2026-11-16/'])
        ->and((float) $basic->amount)->toBe(10000.0) // Basic 20,000 × 15/30
        ->and((float) PayrollEntry::query()->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->sole()->net_pay)->toBe($paid);
});

it('keeps the date when the salary cannot be asked for', function () {
    $employee = jdcHire('Asha', '2026-12-10');
    compensate($employee, 600000, '2026-12-10');
    $manager = tenantUser($this->tenant, ['employee.view', 'employee.lifecycle']);

    expect($this->service->preview($employee, '2026-12-01', $manager)['salary_refusal'])->not->toBeNull();
    $result = $this->service->correct($employee, '2026-12-01', 'Corrected', $manager, withSalary: true);
    expect($result['salary'])->toBeNull()->and($result['salary_refusal'])->not->toBeNull()
        ->and($employee->fresh()->joining_date->toDateString())->toBe('2026-12-01');
});

it('is an action on the profile, with every change on its review', function () {
    $employee = jdcHire('Asha', '2026-12-10', $this->manager);
    compensate($employee, 600000, '2026-12-10');

    Livewire::test(ViewEmployee::class, ['record' => $employee->getRouteKey()])
        ->assertActionVisible('correctJoiningDate')
        ->mountAction('correctJoiningDate')
        ->fillForm(['joining_date' => '2026-12-01', 'reason' => 'Joined on the 1st'])
        ->goToNextWizardStep()
        ->assertMountedActionModalSee(['Probation ends', 'Reporting line starts', 'Left for you'])
        ->callMountedAction()
        ->assertHasNoFormErrors();
    expect($employee->fresh()->joining_date->toDateString())->toBe('2026-12-01')
        ->and(CompensationChange::query()->where('employee_id', $employee->id)->where('status', 'submitted')->count())->toBe(1);

    Livewire::test(ViewEmployee::class, ['record' => $employee->getRouteKey()])
        ->callAction('correctJoiningDate', ['joining_date' => '2026-12-21', 'reason' => 'x'])
        ->assertHasFormErrors(['joining_date']);

    $joiner = jdcHire('Ravi', '2026-12-28');
    Livewire::test(ViewEmployee::class, ['record' => $joiner->getRouteKey()])->assertActionHidden('correctJoiningDate');
});
