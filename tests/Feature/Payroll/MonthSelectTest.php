<?php

declare(strict_types=1);

use App\Domain\Exit\Services\Exits;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Models\SalaryHold;
use App\Domain\Payroll\Services\VariablePayPlans;
use App\Filament\Resources\ExitCases\Pages\ViewExitCase;
use App\Filament\Resources\Loans\Pages\ListLoans;
use App\Filament\Resources\SalaryHolds\Pages\ListSalaryHolds;
use App\Filament\Resources\StatutoryOverrides\Pages\ListStatutoryOverrides;
use App\Filament\Resources\VariablePayPlans\Pages\ListVariablePayPlans;
use App\Filament\Resources\VariablePayRequests\Pages\ListVariablePayRequests;
use App\Filament\Support\MonthSelect;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PayrollTestHelpers.php';

/* Owner, 2026-12-30: a payroll month is chosen from a list, never typed. */

beforeEach(function () {
    $this->travelTo('2026-12-31 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->company = payrollCompany();
    $this->employee = salariedEmployee(600000);
});

it('lists every month once, in order, and keeps a month already chosen', function () {
    expect(MonthSelect::options(today()->subMonthsNoOverflow(1), today()->addMonthsNoOverflow(2), ['2025-04', '2026-12', null, 'soon']))
        ->toBe(['2025-04' => 'Apr 2025', '2026-11' => 'Nov 2026', '2026-12' => 'Dec 2026', '2027-01' => 'Jan 2027', '2027-02' => 'Feb 2027']);
});

it('holds a salary for the month chosen and refuses one that is not on the list', function () {
    $page = Livewire::test(ListSalaryHolds::class)->mountAction('hold')
        ->assertSchemaComponentExists('pay_month', checkComponentUsing: fn ($field) => $field instanceof Select
            && count($field->getOptions()) === 16 && $field->getOptions()['2026-12'] === 'Dec 2026' && $field->getState() === '2026-12');
    $page->fillForm(['employee_id' => $this->employee->id, 'pay_month' => '1999-01', 'reason' => 'Documents pending'])->callMountedAction()->assertHasFormErrors(['pay_month']);
    expect(SalaryHold::query()->count())->toBe(0);

    $page->fillForm(['pay_month' => '2026-11'])->callMountedAction()->assertHasNoFormErrors()->assertNotified('Salary held');
    expect(SalaryHold::query()->sole()->pay_month)->toBe('2026-11');
});

it('offers the months each form accepts', function (string $page, string $action, string $field, string $first, string $last, string $chosen) {
    Livewire::test($page)->mountAction($action)->assertSchemaComponentExists($field, checkComponentUsing: function ($select) use ($first, $last, $chosen) {
        $months = array_keys($select->getOptions());

        return $select instanceof Select && $months[0] === $first && end($months) === $last && $select->getState() === $chosen;
    });
})->with([
    'statutory amount' => [ListStatutoryOverrides::class, 'override', 'pay_month', '2025-12', '2027-03', '2026-12'],
    'variable pay' => [ListVariablePayRequests::class, 'forEmployee', 'pay_month', '2026-11', '2027-12', '2026-12'],
    'loan' => [ListLoans::class, 'onBehalf', 'first_due_month', '2026-12', '2028-12', '2027-01'],
]);

it('keeps the months of an older variable pay plan when its schedule is changed', function () {
    $this->travelTo('2025-06-10 09:00:00');
    $item = SalaryComponent::query()->where('type', 'earning')->where('is_statutory', false)->firstOrFail();
    $plan = app(VariablePayPlans::class)->create($this->employee, $item, [['month' => '2025-07', 'target' => 1000]], 'Sales', $this->hr);
    $this->travelTo('2026-12-31 09:00:00');

    Livewire::test(ListVariablePayPlans::class)
        ->callTableAction('editSchedule', $plan, ['name' => 'Sales incentive', 'reason' => 'Renamed'])
        ->assertHasNoTableActionErrors();
    expect($plan->refresh()->name)->toBe('Sales incentive')->and(array_keys($plan->targets()))->toBe(['2025-07']);
});

it('offers a settlement month from the month of the last working day', function () {
    $case = app(Exits::class)->initiate($this->employee, 'resignation', 'Higher studies', '2026-12-01', '2026-12-31', 30, $this->hr);

    Livewire::test(ViewExitCase::class, ['record' => $case->id])->mountAction('settlementMonth')
        ->assertSchemaComponentExists('month', checkComponentUsing: fn ($field) => $field instanceof Select && array_key_first($field->getOptions()) === '2026-12' && array_key_last($field->getOptions()) === '2027-12')
        ->fillForm(['month' => '2027-01'])->callMountedAction()->assertHasNoFormErrors();
    expect($case->refresh()->settlement_month->format('Y-m'))->toBe('2027-01');
});
