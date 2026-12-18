<?php

use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAccrual;
use App\Domain\Leave\Services\LeaveAdjustments;
use App\Domain\Leave\Services\LeaveBalanceHistory;
use App\Domain\Leave\Services\LeaveBalances;
use App\Domain\Leave\Services\LeaveMonthMovements;
use App\Domain\Leave\Services\OpeningBalances;
use App\Domain\Organisation\Models\Company;
use App\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Filament\Resources\LeaveBalances\Pages\ListLeaveBalances;
use App\Filament\Support\OpeningBalanceAction;
use Livewire\Livewire;

require_once __DIR__.'/LeaveTestHelpers.php';

/* Owner, 2026-12-18: companies just onboarded start everyone at 0, or at the balance HR gives; the policy credits from the next month. */

beforeEach(function () {
    $this->travelTo('2026-12-18 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->alpha = Company::factory()->create(['name' => 'Alpha', 'code' => 'AL']);
    $this->beta = Company::factory()->create(['name' => 'Beta', 'code' => 'BT']);
    $hire = fn (string $name, string $code, Company $company) => app(HireEmployeeAction::class)->handle(['first_name' => $name, 'last_name' => 'Rao'], ['joining_date' => '2025-01-01', 'employee_code' => $code], ['company_id' => $company->id]);
    $this->asha = $hire('Asha', 'AL1', $this->alpha);
    $this->sara = $hire('Sara', 'BT0021', $this->beta);
    $this->sl = LeaveType::query()->where('code', 'SL')->firstOrFail();
    $this->el = LeaveType::query()->where('code', 'EL')->firstOrFail();
    $this->balance = fn ($employee, $type, int $year = 2026) => app(LeaveBalances::class)->balance($employee, $type, $year);
    $this->accrue = fn ($employee, string $on) => app(LeaveAccrual::class)->accrue($employee, $on);
});

/** The live server's case: opening 0.8, twelve credits of 1.5, minus uploads posted over and over, one of them today. */
function liveMess(): void
{
    $t = test();
    app(LeaveAdjustments::class)->opening($t->sara, $t->sl, 0.8, 2026, 'Old system');
    foreach (range(0, 11) as $i) {
        app(LeaveBalances::class)->post($t->sara, $t->sl, 2026, 'accrual', 1.5, null, 'Periodic accrual', "12-2026-{$i}", sprintf('2026-%02d-01', $i + 1));
    }
    app(LeaveAdjustments::class)->adjust($t->sara, $t->sl, -26.6, 'Leave balance upload', 2026, entryDate: '2026-12-10');
    app(LeaveAdjustments::class)->adjust($t->sara, $t->sl, -26.6, 'Leave balance upload', 2026);
}

it('brings a wrong balance to a clean 0, also with minus figures posted the same day, and then follows the policy', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly', 'credit_round_off' => 'half', 'carry_forward_mode' => 'all'], 'EL' => ['days' => 18, 'accrual_frequency' => 'monthly']]);
    liveMess();
    expect(($this->balance)($this->sara, $this->sl)->available())->toBe(-34.4);

    app(OpeningBalances::class)->set($this->sara, [$this->sl->id => 0, $this->el->id => 0], '2026-12-18', 'Just onboarded');
    $balance = ($this->balance)($this->sara, $this->sl)->refresh();
    foreach (['opening', 'accrued', 'adjusted', 'used', 'closing'] as $figure) {
        expect((float) $balance->{$figure})->toBe(0.0);
    }

    // Nothing more is credited this month, in a type never credited before either; the ledger keeps every entry.
    expect(($this->accrue)($this->sara, '2026-12-31'))->toBe(0)
        ->and(round(abs((float) LeaveLedgerEntry::query()->where('employee_id', $this->sara->id)->where('leave_type_id', $this->sl->id)->sum('days')), 2))->toBe(0.0)
        ->and(LeaveLedgerEntry::query()->where('employee_id', $this->sara->id)->where('leave_type_id', $this->sl->id)->count())->toBe(17);

    // Real balance the same day: it replaces the 0. Then 1.25 a month from January.
    app(OpeningBalances::class)->set($this->sara, [$this->sl->id => 9], '2026-12-18', 'Go-live');
    expect(($this->balance)($this->sara, $this->sl)->refresh()->available())->toBe(9.0);
    app(LeaveAccrual::class)->closeYear($this->sara, 2026);
    ($this->accrue)($this->sara, '2027-02-02');
    $next = ($this->balance)($this->sara, $this->sl, 2027);
    expect((float) $next->opening)->toBe(9.0)->and((float) $next->accrued)->toBe(2.5);
});

it('credits from the month after the date, and counts leave and adjustments posted afterwards', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly']]);
    app(OpeningBalances::class)->set($this->asha, [$this->sl->id => 4], '2026-10-01', 'Go-live');
    ($this->accrue)($this->asha, '2026-12-18');
    app(LeaveAdjustments::class)->adjust($this->asha, $this->sl, -1, 'Missed leave');
    $balance = ($this->balance)($this->asha, $this->sl);
    expect((float) $balance->opening)->toBe(4.0)->and((float) $balance->accrued)->toBe(2.5)->and((float) $balance->adjusted)->toBe(-1.0)->and($balance->available())->toBe(5.5);

    // Given again, it replaces the adjustment made since; a third time nothing is left to do. An older opening() never adds to it.
    expect(app(OpeningBalances::class)->set($this->asha, [$this->sl->id => 4], '2026-10-01', 'Go-live')['kept'])->toBe([])
        ->and($balance->refresh()->available())->toBe(6.5)
        ->and(app(OpeningBalances::class)->set($this->asha, [$this->sl->id => 4], '2026-10-01', 'Go-live')['kept'])->toBe([$this->sl->id])
        ->and(app(LeaveAdjustments::class)->opening($this->asha, $this->sl, 3, 2026, 'Old way'))->toBeNull()
        ->and($balance->refresh()->available())->toBe(6.5);

    // Given on an earlier date: October's credit is due again, beside November's and December's.
    app(OpeningBalances::class)->set($this->asha, [$this->sl->id => 2], '2026-09-15', 'Put right');
    ($this->accrue)($this->asha, '2026-12-18');
    expect(($this->balance)($this->asha, $this->sl)->refresh()->available())->toBe(5.75);

    expect(fn () => app(OpeningBalances::class)->set($this->asha, [$this->sl->id => -1], '2026-12-18', 'x'))->toThrow(RuntimeException::class, 'cannot be negative');
});

it('never brings a wrong upload back when the real balance is given as on an earlier day than the reset', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly', 'credit_round_off' => 'half']]);
    liveMess();
    ($this->accrue)($this->sara, '2026-12-18'); // the 18 credited is put right first: -3
    app(OpeningBalances::class)->set($this->sara, [$this->sl->id => 0], '2026-12-18', 'Just onboarded');

    app(OpeningBalances::class)->set($this->sara, [$this->sl->id => 9], '2026-12-01', 'Go-live');
    ($this->accrue)($this->sara, '2026-12-18');
    expect(($this->balance)($this->sara, $this->sl)->refresh()->available())->toBe(9.0);

    // As on October: November and December count on top, at 1.25 each although they were credited as 1.5.
    app(OpeningBalances::class)->set($this->sara, [$this->sl->id => 9], '2026-10-31', 'Go-live');
    ($this->accrue)($this->sara, '2026-12-18');
    $balance = ($this->balance)($this->sara, $this->sl)->refresh();
    expect((float) $balance->accrued)->toBe(2.5)->and((float) $balance->adjusted)->toBe(0.0)->and($balance->available())->toBe(11.5);
});

it('shows the balance from the opening on, with what it replaced apart', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly', 'credit_round_off' => 'half']]);
    liveMess();
    app(OpeningBalances::class)->set($this->sara, [$this->sl->id => 0], '2026-12-18', 'Just onboarded');
    $history = app(LeaveBalanceHistory::class)->of(($this->balance)($this->sara, $this->sl));

    expect($history['policy'])->toContain('15 days a year, credited monthly (1.25 a month).')
        ->and(array_column($history['entries'], 'movement'))->toBe(['Opening balance'])
        ->and($history['totals'])->toBe(['credited' => 0.0, 'taken off' => 0.0, 'balance' => 0.0])
        ->and($history['earlier'])->toHaveCount(16);
    $html = view('filament.leave.balance-history', $history)->render();
    expect($html)->toContain('Replaced by the opening balance (16)')->toContain('Just onboarded');

    $months = collect(app(LeaveMonthMovements::class)->for($this->sara, 2026)['types'])->firstWhere('type_id', $this->sl->id);
    expect($months['added'])->toBe(0.0)->and($months['subtracted'])->toBe(0.0);
});

it('sets everyone to 0 from Leave balances, or only those chosen to a balance each', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly'], 'EL' => ['days' => 12, 'accrual_frequency' => 'monthly']]);
    liveMess();
    ($this->accrue)($this->asha, '2026-12-18');

    Livewire::test(ListLeaveBalances::class)->mountAction(OpeningBalanceAction::NAME)
        ->goToNextWizardStep()->goToNextWizardStep()
        ->callMountedAction()->assertHasNoFormErrors()->assertNotified('Opening balances set for 2 employees');
    foreach ([$this->asha, $this->sara] as $employee) {
        foreach ([$this->sl, $this->el] as $type) {
            $balance = ($this->balance)($employee, $type)->refresh();
            expect($balance->available())->toBe(0.0)->and((float) $balance->accrued)->toBe(0.0);
        }
        expect(($this->accrue)($employee, '2026-12-31'))->toBe(0);
    }

    // One company, a balance for one person and one leave type; blank cells change nothing.
    Livewire::test(ListLeaveBalances::class)->mountAction(OpeningBalanceAction::NAME)
        ->fillForm(['company_id' => [$this->beta->id], 'start' => 'blank'])->goToNextWizardStep()
        ->fillForm(['balances' => ['e'.$this->sara->id => ['t'.$this->sl->id => '7.5']]])->goToNextWizardStep()
        ->callMountedAction()->assertHasNoFormErrors()->assertNotified('Opening balances set for 1 employee');
    expect(($this->balance)($this->sara, $this->sl)->refresh()->available())->toBe(7.5)
        ->and(($this->balance)($this->sara, $this->el)->refresh()->available())->toBe(0.0)
        ->and(($this->balance)($this->asha, $this->sl)->refresh()->available())->toBe(0.0);
});

it('refuses a wrong figure, a date outside the leave year, and people without the right', function () {
    $data = ['as_on' => '2026-12-18', 'note' => 'Go-live', 'balances' => ['e'.$this->asha->id => ['t'.$this->sl->id => 'ten']]];
    expect(fn () => OpeningBalanceAction::assign($this->hr, $data))->toThrow(RuntimeException::class, 'enter a number from 0 to 999')
        ->and(fn () => OpeningBalanceAction::assign($this->hr, ['balances' => []] + $data))->toThrow(RuntimeException::class, 'Enter at least one balance')
        ->and(fn () => OpeningBalanceAction::assign($this->hr, ['as_on' => '2026-12-19'] + $data))->toThrow(RuntimeException::class, 'up to today')
        ->and(fn () => OpeningBalanceAction::assign($this->hr, ['as_on' => '2025-12-31'] + $data))->toThrow(RuntimeException::class, 'this leave year')
        ->and(fn () => OpeningBalanceAction::assign(tenantUser($this->tenant, ['leave.view']), $data))->toThrow(RuntimeException::class, 'cannot change leave balances');

    $this->actingAs(tenantUser($this->tenant, ['leave.view', 'employee.view']));
    Livewire::test(ListLeaveBalances::class)->assertActionHidden(OpeningBalanceAction::NAME);
});

it('lists leave already approved for later days, which the balance does not take off', function () {
    LeaveRequest::query()->create(['employee_id' => $this->asha->id, 'leave_type_id' => $this->sl->id, 'from_date' => '2026-12-17', 'to_date' => '2026-12-22', 'days' => 4, 'status' => 'approved', 'reason' => 'Trip',
        'dates' => [['date' => '2026-12-17', 'days' => 1], ['date' => '2026-12-18', 'days' => 1], ['date' => '2026-12-21', 'days' => 1], ['date' => '2026-12-22', 'days' => 0.5]]]);

    expect(app(OpeningBalances::class)->approvedAfter([$this->asha->id, $this->sara->id], '2026-12-18'))->toBe([$this->asha->id => [$this->sl->id => 1.5]]);
});

it('gives a new hire the balance chosen in the wizard, and the policy from the next month', function () {
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly', 'joiner_credit' => 'proportionate'], 'EL' => ['days' => 12, 'accrual_frequency' => 'monthly']]);
    $fill = fn (string $name, array $more) => ['first_name' => $name, 'last_name' => 'New', 'company_id' => $this->alpha->id, 'joining_date' => '2026-12-10', 'employee_code_mode' => 'auto'] + $more;
    Livewire::test(CreateEmployee::class)->fillForm($fill('Meera', ['opening_leave_mode' => 'set']))
        ->fillForm(['opening_leave' => ['t'.$this->sl->id => '3', 't'.$this->el->id => '0']])->call('create')->assertHasNoFormErrors();
    $meera = Employee::query()->whereHas('person', fn ($q) => $q->where('first_name', 'Meera'))->firstOrFail();
    expect(($this->balance)($meera, $this->sl)->available())->toBe(3.0)
        ->and(LeaveLedgerEntry::query()->where('employee_id', $meera->id)->where('type', 'opening')->first()->entry_date->toDateString())->toBe('2026-12-10');
    ($this->accrue)($meera, '2026-12-31');
    expect(($this->balance)($meera, $this->sl)->refresh()->available())->toBe(3.0)->and(($this->balance)($meera, $this->el)->refresh()->available())->toBe(0.0);
    ($this->accrue)($meera, '2027-01-01');
    expect((float) ($this->balance)($meera, $this->sl, 2027)->accrued)->toBe(1.25);

    // Left as it is, the policy decides, as before.
    Livewire::test(CreateEmployee::class)->fillForm($fill('Rohan', []))->call('create')->assertHasNoFormErrors();
    $rohan = Employee::query()->whereHas('person', fn ($q) => $q->where('first_name', 'Rohan'))->firstOrFail();
    expect(LeaveLedgerEntry::query()->where('employee_id', $rohan->id)->where('type', 'opening')->exists())->toBeFalse();
    ($this->accrue)($rohan, '2026-12-31');
    expect(($this->balance)($rohan, $this->sl)->available())->toBe(round(1.25 * 22 / 31, 2));
});
