<?php

use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAccrual;
use App\Domain\Leave\Services\LeaveBalances;
use App\Domain\Organisation\Models\Company;

require_once __DIR__.'/LeaveTestHelpers.php';

/* Owner, 2026-12-18: sick leave of 15 a year showed 18 accrued (1.25 a month rounded up to 1.5, twelve times). A month is 1.25. */

beforeEach(function () {
    $this->travelTo('2026-12-18 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $company = Company::factory()->create();
    $this->employee = app(HireEmployeeAction::class)->handle(['first_name' => 'Tara', 'last_name' => 'Shah'], ['joining_date' => '2025-01-01', 'employee_code' => 'EMP1'], ['company_id' => $company->id]);
    $this->sl = LeaveType::query()->where('code', 'SL')->firstOrFail();
});

function accrued(): float
{
    return (float) LeaveLedgerEntry::query()->where('employee_id', test()->employee->id)->where('leave_type_id', test()->sl->id)->where('type', 'accrual')->sum('days');
}

it('credits 1.25 every month for 15 a year, also when the policy rounds credits', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly', 'credit_round_off' => 'half']]);
    app(LeaveAccrual::class)->accrue($this->employee, '2026-12-18');

    $months = LeaveLedgerEntry::query()->where('employee_id', $this->employee->id)->where('leave_type_id', $this->sl->id)->orderBy('entry_date')->pluck('days')->map(fn ($d) => (float) $d)->all();
    expect($months)->toBe(array_fill(0, 12, 1.25))
        ->and((float) app(LeaveBalances::class)->balance($this->employee, $this->sl, 2026)->accrued)->toBe(15.0);
});

it('adds up to the year when the figure does not divide by twelve, and rounds a credit made once a year', function () {
    leavePolicy(['SL' => ['days' => 10, 'accrual_frequency' => 'monthly'], 'CL' => ['days' => 7.4, 'accrual_frequency' => 'annual', 'credit_round_off' => 'half']]);
    app(LeaveAccrual::class)->accrue($this->employee, '2026-12-18');

    $cl = LeaveType::query()->where('code', 'CL')->firstOrFail();
    expect(accrued())->toBe(10.0)
        ->and(LeaveLedgerEntry::query()->where('leave_type_id', $this->sl->id)->pluck('days')->map(fn ($d) => (float) $d)->unique()->sort()->values()->all())->toBe([0.83, 0.84])
        ->and((float) app(LeaveBalances::class)->balance($this->employee, $cl, 2026)->accrued)->toBe(7.5);
});

it('takes back once what the old month-by-month rounding credited over the policy', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly', 'credit_round_off' => 'half']]);
    // What the accrual posted before the fix: 1.25 rounded up to 1.5 in every month.
    foreach (range(0, 11) as $i) {
        app(LeaveBalances::class)->post($this->employee, $this->sl, 2026, 'accrual', 1.5, null, 'Periodic accrual', "12-2026-{$i}", sprintf('2026-%02d-01', $i + 1));
    }
    expect(accrued())->toBe(18.0);

    app(LeaveAccrual::class)->accrue($this->employee, '2026-12-18');
    $correction = LeaveLedgerEntry::query()->where('accrual_key', 'rounding-12-2026')->first();
    expect(accrued())->toBe(15.0)
        ->and((float) $correction->days)->toBe(-3.0)
        ->and($correction->note)->toBe('Correction: 18 credited with every month rounded; the policy gives 15 to date');

    // Once only.
    app(LeaveAccrual::class)->accrue($this->employee, '2026-12-19');
    expect(accrued())->toBe(15.0);
});

it('leaves credits alone that the old rounding did not give, such as under an earlier policy', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly', 'credit_round_off' => 'half']]);
    foreach (range(0, 11) as $i) {
        app(LeaveBalances::class)->post($this->employee, $this->sl, 2026, 'accrual', 1.0, null, 'Periodic accrual', "12-2026-{$i}", sprintf('2026-%02d-01', $i + 1));
    }

    app(LeaveAccrual::class)->accrue($this->employee, '2026-12-18');
    expect(accrued())->toBe(12.0)->and(LeaveLedgerEntry::query()->where('accrual_key', 'rounding-12-2026')->exists())->toBeFalse();
});
