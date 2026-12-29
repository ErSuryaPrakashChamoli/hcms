<?php

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Models\EmployeeBankAccount;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Experience\Services\SavedViews;
use App\Domain\Organisation\Models\Department;
use App\Domain\Payroll\Imports\PayAdjustmentImports;
use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\PayrollReport;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\RunAdjustments;
use App\Filament\Pages\RunPayroll;
use App\Filament\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Filament\Resources\PayrollRuns\RelationManagers\EntriesRelationManager;
use App\Filament\Resources\PayrollRuns\Widgets\RunCockpit;
use App\Filament\Support\PayBreakdown;
use App\Filament\Support\PayrollReportActions;
use Filament\Facades\Filament;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

require_once __DIR__.'/../HroneParity/DataImport/Di4Helpers.php';

/*
| Owner, 2026-12-29: the salaries of a run as a file with every earning, deduction, bank account and attendance day, or any
| columns; pay and deductions added to the run for one, several or many people; what can be corrected shown on the run; and
| the breakdown in words.
*/

beforeEach(function () {
    $this->travelTo('2026-09-25 10:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->approver = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    $this->company = payrollCompany();
    $this->runs = app(PayrollRuns::class);
    $this->report = app(PayrollReport::class);
    $this->a = salariedEmployee(600000);
    $this->b = salariedEmployee(480000);
    EmployeeBankAccount::create(['employee_id' => $this->a->id, 'account_holder_name' => 'A', 'bank_name' => 'HDFC', 'account_number' => '00501002345678901', 'ifsc' => 'HDFC0000001', 'is_primary' => true]);
    $this->run = $this->runs->calculate($this->runs->open($this->company, 2026, 9, $this->hr), $this->hr);
});

/** @return list<array<string, string>> the CSV's rows by heading */
function prcCsv(string $csv): array
{
    $rows = array_map(fn (string $line) => str_getcsv($line), array_filter(explode("\n", trim($csv))));
    $head = array_shift($rows);

    return array_map(fn (array $row) => array_combine($head, $row), $rows);
}

function prcEntry(PayrollRun $run, $employee): PayrollEntry
{
    return PayrollEntry::query()->with('lines')->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->sole();
}

it('gives every earning and deduction a column that adds up, with the bank account, and paid and LOP days', function () {
    $csv = $this->report->file($this->run, $this->report->layout('salary', $this->run), 'csv', $this->hr);
    $row = collect(prcCsv($csv))->firstWhere('Employee code', $this->a->employee_code);
    $entry = prcEntry($this->run, $this->a);
    $sum = fn (array $types) => round((float) $entry->lines->whereIn('type', $types)->sum(fn ($l) => (float) $row[$l->name]), 2);

    expect($row['Account number'])->toContain('00501002345678901')->and($row['IFSC code'])->toBe('HDFC0000001')
        ->and($row)->toHaveKeys(['Paid days', 'LOP days', 'Gross', 'Net pay'])->not->toHaveKeys(['1 Sep Tue', 'Present'])
        ->and($sum(['earning', 'reimbursement']))->toBe((float) $entry->total_earnings)->toBe((float) $row['Total earnings'])
        ->and($sum(['deduction']))->toBe((float) $entry->total_deductions)->toBe((float) $row['Total deductions'])
        ->and((float) $row['Net pay'])->toBe((float) $entry->net_pay);
    expect(AuditEvent::query()->where('action', 'EXPORT')->latest('id')->first()->metadata)->toMatchArray(['rows' => 2, 'full_account_numbers' => true, 'format' => 'csv']);
});

it('puts every day of the pay period in the full file, on the payroll calendar', function () {
    $this->run->period->forceFill(['start_date' => '2026-08-25', 'end_date' => '2026-09-24'])->saveQuietly();
    AttendanceRecord::query()->create(['employee_id' => $this->a->id, 'date' => '2026-08-25', 'status' => 'present', 'scheduled_minutes' => 480, 'worked_minutes' => 480]);
    $run = $this->run->fresh();
    $rows = prcCsv($this->report->file($run, $this->report->layout('full', $run), 'csv', $this->hr));
    $row = collect($rows)->firstWhere('Employee code', $this->a->employee_code);
    expect(array_keys($row))->toContain('25 Aug Tue', '24 Sep Thu')->not->toContain('24 Aug Mon', '25 Sep Fri')
        ->and($row['25 Aug Tue'])->toBe('P')->and($row)->toHaveKeys(['Present', 'Paid leave', 'Absent', 'Net pay', 'Account number']);
});

it('keeps account numbers whole in Excel, and masked for people who may not see them', function () {
    $file = $this->report->file($this->run, ['employee_code', 'account_number', 'net_pay'], 'xlsx', $this->hr);
    $path = tempnam(sys_get_temp_dir(), 'prc');
    file_put_contents($path, $file);
    $reader = new Reader;
    $reader->open($path);
    $cells = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $cells[] = $row->toArray();
        }
    }
    $reader->close();
    unlink($path);
    expect($cells[0])->toBe(['Employee code', 'Account number', 'Net pay'])->and(array_column($cells, 1))->toContain('00501002345678901');

    $viewer = tenantUser($this->tenant, ['payroll.view']);
    $this->actingAs($viewer);
    $csv = $this->report->file($this->run, ['employee_code', 'account_number', 'pan'], 'csv', $viewer);
    expect($csv)->not->toContain('00501002345678901')->not->toContain('PAN')->toContain('8901');
    expect(fn () => $this->report->file($this->run, ['name'], 'csv', tenantUser($this->tenant, ['employee.view'])))->toThrow(RuntimeException::class);
});

it('downloads the columns the person picks, keeps them under a name, and offers them again', function () {
    $department = Department::factory()->create(['name' => 'Night desk']);
    EmployeePosition::query()->where('employee_id', $this->a->id)->update(['department_id' => $department->id]);
    ReportingRelationship::query()->where('employee_id', $this->a->id)->delete();
    ReportingRelationship::query()->create(['employee_id' => $this->a->id, 'manager_id' => $this->b->id, 'type' => 'functional', 'is_primary' => true, 'effective_from' => '2025-01-01']);
    $columns = ['employee' => ['employee_code'], 'organisation' => ['company_id', 'department_id', 'division_id', 'manager'], 'deduction' => ['net_pay'], 'bank' => [], 'attendance' => [], 'salary' => [], 'earning' => [], 'employer' => [], 'status' => []];

    Livewire::test(ViewPayrollRun::class, ['record' => $this->run->getRouteKey()])
        ->callAction('report', ['format' => 'csv', 'save_as' => 'Finance', 'columns' => $columns])->assertHasNoActionErrors()->assertFileDownloaded('payroll-2026-09-finance.csv');
    $view = app(SavedViews::class)->for($this->hr->fresh(), PayrollReportActions::REGISTER)[0];
    expect($view['name'])->toBe('Finance')->and($view['filters']['columns'])->toEqualCanonicalizing(['employee_code', 'company_id', 'department_id', 'division_id', 'manager', 'net_pay']);

    $row = collect(prcCsv($this->report->file($this->run, $view['filters']['columns'], 'csv', $this->hr)))->firstWhere('Employee code', $this->a->employee_code);
    expect($row['Department'])->toBe('Night desk')->and($row['Manager'])->toBe($this->b->person->full_name)->and($row['Company (entity)'])->toBe($this->company->name);

    $table = Livewire::test(EntriesRelationManager::class, ['ownerRecord' => $this->run, 'pageClass' => ViewPayrollRun::class]);
    $table->callTableAction('downloadBreakup')->assertFileDownloaded('payroll-2026-09-salary-breakup.csv');
    $table->mountTableAction('downloadColumns')->fillForm(['layout' => 'view:'.$view['id']])->assertSchemaStateSet(['columns.bank' => [], 'columns.deduction' => ['net_pay']]);
});

it('adds an item for one person or several, returns the run to draft, and pays it after recalculation', function () {
    $before = (float) prcEntry($this->run, $this->a)->net_pay;
    $entry = prcEntry($this->run, $this->a);
    Livewire::test(EntriesRelationManager::class, ['ownerRecord' => $this->run, 'pageClass' => ViewPayrollRun::class])
        ->callTableAction('addPay', $entry, ['type' => 'deduction', 'name' => 'Laptop damage', 'amount' => 2500])->assertRedirect();
    expect($this->run->refresh()->status)->toBe('draft');

    Livewire::test(RunCockpit::class, ['runId' => $this->run->id])->assertSeeHtml('data-corrections')
        ->callAction('addPay', ['type' => 'reimbursement', 'name' => 'Travel', 'people' => [['employees' => [$this->a->id, $this->b->id], 'amount' => 1000]]])->assertRedirect();
    expect(PayrollAdjustment::query()->count())->toBe(3);

    $run = $this->runs->calculate($this->run->fresh(), $this->hr);
    expect((float) prcEntry($run, $this->a)->net_pay)->toBe($before - 2500 + 1000);
    $rows = collect(prcCsv(app()->make(PayrollReport::class)->file($run, $this->report->layout('salary', $run), 'csv', $this->hr)))->keyBy('Employee code');
    expect((float) $rows[$this->a->employee_code]['Laptop damage'])->toBe(2500.0)->and((float) $rows[$this->b->employee_code]['Laptop damage'])->toBe(0.0)
        ->and((float) $rows[$this->b->employee_code]['Travel'])->toBe(1000.0);
});

it('refuses an approved run until it is reopened, then takes the correction', function () {
    $run = $this->runs->approve($this->runs->validate($this->run), $this->approver, 'ok');
    $add = fn () => app(RunAdjustments::class)->add($run->fresh(), ['type' => 'arrear', 'name' => 'August shortfall'], [$this->a->id => 500], $this->hr);
    expect($add)->toThrow(RuntimeException::class, 'Reopen it first');
    Livewire::test(RunCockpit::class, ['runId' => $run->id])->assertDontSeeHtml('data-corrections')->assertSee('Reopen to correct')
        ->callAction('reopen', ['reason' => 'Shortfall']);
    expect($run->refresh()->status)->toBe('draft')->and($add()['added'])->toBe(1);
    Livewire::test(RunCockpit::class, ['runId' => $run->id])->assertSeeHtml('data-corrections')->assertSeeHtml('data-correct="attendance"')->assertSeeHtml('data-correct="advances"');

    // Somebody who may only look sees no way to add.
    $this->actingAs(tenantUser($this->tenant, ['payroll.view']));
    Livewire::test(RunCockpit::class, ['runId' => $run->id])->assertDontSeeHtml('data-correct="earning"')->assertDontSeeHtml('data-correct="attendance"');
    expect(fn () => app(RunAdjustments::class)->add($run->fresh(), ['type' => 'earning', 'name' => 'X'], [$this->a->id => 5], auth()->user()))->toThrow(RuntimeException::class);
});

it('takes the filled sheet: blank rows skipped, wrong ones refused, the rest paid', function () {
    $sheet = app(PayAdjustmentImports::class)->sheet($this->run);
    expect($sheet)->toContain($this->a->employee_code)->toContain($this->b->employee_code)->toContain('2026-09');

    $c = salariedEmployee(300000);
    $bonus = SalaryComponent::query()->where('type', 'earning')->where('is_statutory', false)->where('status', 'active')->first();
    $csv = "Employee code,Employee,Pay month,Type,Amount (days for loss of pay),Description,Pay item\n"
        ."{$this->a->employee_code},A,2026-09,Pay,5000,Festival bonus,\n{$this->b->employee_code},B,2026-09,Loss of pay,1,,\n{$c->employee_code},C,2026-09,,,,\n"
        ."{$c->employee_code},C,2026-09,Gift,100,X,\n{$this->b->employee_code},B,2026-09,Pay,700,,\"{$bonus->name}\"\n";
    $import = di4Stage(PayAdjustmentImports::TYPE, $csv, [], $this->hr);
    expect(di4Rows($import)->pluck('action')->values()->all())->toBe(['create', 'create', 'skip', 'error', 'create']);
    di4Run($import, $this->hr);

    expect($this->run->refresh()->status)->toBe('draft')->and(PayrollAdjustment::query()->pluck('name')->all())->toBe(['Festival bonus', 'Loss of pay', $bonus->name]);
    $run = $this->runs->calculate($this->run, $this->hr);
    expect(prcEntry($run, $this->a)->lines->firstWhere('name', 'Festival bonus')->amount)->toEqual(5000)->and((float) prcEntry($run, $this->b)->lop_days)->toBe(1.0);

    // The same file again adds nothing; an approved month takes nothing.
    expect(di4Rows(di4Stage(PayAdjustmentImports::TYPE, $csv, [], $this->hr))->pluck('action')->values()->all())->toBe(['skip', 'skip', 'skip', 'error', 'skip']);
    $this->runs->approve($this->runs->validate($run), $this->approver, 'ok');
    expect(di4Rows(di4Stage(PayAdjustmentImports::TYPE, str_replace('5000', '5001', $csv), [], $this->hr))->first()->errors)->toContain('Payroll for '.$run->period->label().' is approved. Reopen it first.');
});

it('shows the breakdown in words, without raw data', function () {
    $entry = prcEntry($this->run, $this->a);
    $pay = PayBreakdown::of($entry);
    expect($pay['sections']['earnings']['lines'])->toHaveCount($entry->lines->whereIn('type', ['earning', 'reimbursement'])->count())
        ->and(collect($pay['sections']['deductions']['lines'])->firstWhere('name', 'Provident fund (employee)')['how'])->toMatch('/^12% of [\d,]+\.\d{2}$/');
    Livewire::test(EntriesRelationManager::class, ['ownerRecord' => $this->run, 'pageClass' => ViewPayrollRun::class])
        ->mountTableAction('detail', $entry)->assertMountedActionModalSeeHtml('data-section="employer"')->assertMountedActionModalSee('Net pay')->assertMountedActionModalDontSee('proration_basis');
    expect(view('filament.payroll.breakdown', ['pay' => $pay, 'dayAdjustments' => []])->render())->not->toContain('{&quot;')->not->toContain('checksum')->not->toContain('_id');
});

it('offers the same on Run payroll', function () {
    Livewire::test(RunPayroll::class, ['company' => (string) $this->company->id, 'month' => '2026-09', 'step' => 'calculate'])->call('load')->set('step', 'calculate')
        ->assertSeeHtml('data-corrections')->assertSee('Download report')
        ->callAction('addPay', ['type' => 'earning', 'name' => 'Referral', 'people' => [['employees' => [$this->a->id], 'amount' => 900]]])->assertHasNoActionErrors();
    expect(PayrollAdjustment::query()->sole()->name)->toBe('Referral')->and($this->run->refresh()->status)->toBe('draft');
});
