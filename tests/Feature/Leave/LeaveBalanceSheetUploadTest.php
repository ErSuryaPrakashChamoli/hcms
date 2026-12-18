<?php

use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\ImportCatalogue;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Leave\Imports\LeaveBalanceChangeImports;
use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAccrual;
use App\Domain\Leave\Services\LeaveAdjustments;
use App\Domain\Leave\Services\LeaveBalanceHistory;
use App\Domain\Leave\Services\LeaveBalances;
use App\Domain\Leave\Services\OpeningBalances;
use App\Domain\Organisation\Models\Company;
use App\Filament\Pages\DataImport;
use App\Filament\Resources\LeaveBalances\Pages\ListLeaveBalances;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;
use Livewire\Livewire;

require_once __DIR__.'/LeaveTestHelpers.php';

/* Owner, 2026-12-18: the Leave balance upload on the same sheet as the opening balance — a row per employee, a column per leave type. */

beforeEach(function () {
    $this->travelTo('2026-09-25 10:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $company = Company::factory()->create();
    $hire = fn (string $first, string $last, string $code) => app(HireEmployeeAction::class)->handle(['first_name' => $first, 'last_name' => $last], ['joining_date' => '2025-01-01', 'employee_code' => $code], ['company_id' => $company->id]);
    $this->asha = $hire('Asha', 'Rao', 'EMP1');
    $this->ravi = $hire('Ravi', 'Kumar', 'EMP2');
    $this->el = LeaveType::query()->where('code', 'EL')->firstOrFail();
    $this->cl = LeaveType::query()->where('code', 'CL')->firstOrFail();
});

function changeUpload(string $csv): EmployeeImport
{
    $service = app(LeaveBalanceChangeImports::class);
    $path = EmployeeImports::directory().'/'.uniqid().'.csv';
    Storage::disk('local')->put($path, $csv);
    $import = $service->register($path, 'balances.csv', auth()->user());
    $service->inspect($import);
    $service->map($import->refresh(), $import->refresh()->mapping);

    return $service->validate($import->refresh());
}

function changeRun(EmployeeImport $import): EmployeeImport
{
    $service = app(LeaveBalanceChangeImports::class);
    $service->approve($import, auth()->user(), 'Corrections');

    return $service->run($import->refresh(), auth()->user());
}

it('has the columns of the opening balance sheet, with a date and no kind', function () {
    $rows = iterator_to_array(Reader::fromString(app(LeaveBalanceChangeImports::class)->template())->getRecords(), false);

    expect($rows[0])->toBe(['Employee code', 'Employee name', 'Date', 'Earned leave', 'Casual leave', 'Sick leave', 'Maternity leave',
        'Paternity leave', 'Bereavement leave', 'Restricted holiday', 'Note'])
        ->and(array_slice($rows[1], 0, 5))->toBe(['EMP1', 'Asha Rao', '25-09-2026', '2', '-1'])
        ->and($rows[2][0])->toBe('EMP2');

    $sample = changeUpload(app(LeaveBalanceChangeImports::class)->template());
    expect($sample->error_count)->toBe(0)->and($sample->update_count)->toBe(2);
});

it('adds and takes away the days of each column on the date given', function () {
    app(LeaveAdjustments::class)->adjust($this->asha, $this->cl, 4, 'Start');
    $import = changeUpload("Employee code,Employee name,Date,Earned leave,Casual leave,Sick leave,Note\n"
        ."EMP1,Asha Rao,10-09-2026,2,-1.5,0,Correction\n"
        ."EMP2,Ravi Kumar,,1,,,\n"
        ."EMP2,,01-09-2026,0,,,\n"
        ."EMP1,,01-10-2026,1,,,\n"
        ."EMP1,,10-09-2026,two,,,\n"
        ."EMP1,Someone Else,10-09-2026,1,,,\n");

    expect($import->update_count)->toBe(2)->and($import->skip_count)->toBe(1)->and($import->error_count)->toBe(3);
    $rows = $import->rows()->orderBy('row_number')->get();
    expect($rows[2]->match['reason'])->toBe('No change given.')
        ->and($rows[3]->errors)->toBe(['Date cannot be after today.'])
        ->and($rows[4]->errors)->toBe(['Earned leave must be a number.'])
        ->and($rows[5]->errors[0])->toContain('is not EMP1');

    changeRun($import);
    $balances = app(LeaveBalances::class);
    expect($balances->balance($this->asha, $this->el, 2026)->available())->toBe(2.0)
        ->and($balances->balance($this->asha, $this->cl, 2026)->available())->toBe(2.5)
        ->and($balances->balance($this->ravi, $this->el, 2026)->available())->toBe(1.0)
        ->and($import->rows()->where('row_number', 1)->value('result'))->toBe('10 Sep 2026: Earned leave +2, Casual leave -1.5');

    $entries = LeaveLedgerEntry::query()->where('type', 'adjustment')->orderBy('id')->get();
    expect($entries->where('employee_id', $this->asha->id)->where('note', 'Correction')->map(fn ($e) => $e->entry_date->toDateString())->unique()->values()->all())->toBe(['2026-09-10'])
        ->and($entries->firstWhere('employee_id', $this->ravi->id)->entry_date->toDateString())->toBe('2026-09-25');
});

it('refuses a change dated before an opening balance as on a later day, which already counts it', function () {
    app(OpeningBalances::class)->set($this->asha, [$this->el->id => 5], '2026-09-15', 'Go-live');
    app(LeaveAdjustments::class)->opening($this->asha, $this->cl, 3, 2026, 'Carried from the old system');

    $import = changeUpload("Employee code,Date,EL,CL\nEMP1,10-09-2026,1,1\nEMP1,15-09-2026,1,\n");

    expect($import->rows()->where('row_number', 1)->first()->errors)->toBe(['Earned leave: the opening balance as on 15 Sep 2026 already counts this date.'])
        ->and($import->rows()->where('row_number', 2)->first()->action)->toBe('update');
});

it('runs as the Leave balance process of Data import', function () {
    $process = ImportCatalogue::find('time_office.leave_balance');
    $sample = iterator_to_array(Reader::fromString(ImportCatalogue::csv($process, true))->getRecords(), false);
    expect($process['type'])->toBe(LeaveBalanceChangeImports::TYPE)
        ->and(array_slice($sample[0], 0, 4))->toBe(['Employee code', 'Employee name', 'Date', 'Earned leave'])
        ->and(ImportTypes::modes(LeaveBalanceChangeImports::TYPE))->toBeNull();

    $file = UploadedFile::fake()->createWithContent('balances.csv', "Employee code,Date,EL,CL\nEMP1,01-09-2026,3,\n");
    Livewire::withQueryParams(['process' => 'time_office.leave_balance'])->test(DataImport::class)
        ->assertSet('step', 2)->call('toPrepare')->assertSet('step', 3)
        ->fillForm(['file' => $file])->call('uploadAndCheck')->assertSet('step', 4)->assertSet('mappingError', null)
        ->fillForm(['reason' => 'Corrections'])->call('submit')->assertSee('Import finished');

    expect(app(LeaveBalances::class)->balance($this->asha, $this->el, 2026)->available())->toBe(3.0);
});

it('refuses the same change again, from an earlier upload or further down the file', function () {
    changeRun(changeUpload("Employee code,Date,Sick leave\nEMP1,10-09-2026,-2\n"));

    $again = changeUpload("Employee code,Date,Sick leave,Note\nEMP1,10-09-2026,-2,\nEMP2,10-09-2026,-1,\nEMP2,10-09-2026,-1,\nEMP1,10-09-2026,-2,Second correction\n");
    $rows = $again->rows()->orderBy('row_number')->get();
    expect($rows[0]->errors)->toBe(['Sick leave: -2 on 10 Sep 2026 is already on file. Change the note to post it again.'])
        ->and($rows[1]->action)->toBe('update')
        ->and($rows[2]->errors)->toBe(['Sick leave: -1 on 10 Sep 2026 is also in row 2.'])
        ->and($rows[3]->action)->toBe('update');
});

it('shows every credit and debit of a balance row with the balance after each and the policy rule', function () {
    leavePolicy(['EL' => ['days' => 15, 'accrual_frequency' => 'monthly', 'credit_round_off' => 'half']]);
    app(LeaveAccrual::class)->accrue($this->asha, '2026-02-10');
    app(LeaveAdjustments::class)->adjust($this->asha, $this->el, -0.5, 'Correction');
    $balance = LeaveBalance::query()->where('employee_id', $this->asha->id)->where('leave_type_id', $this->el->id)->firstOrFail();

    $history = app(LeaveBalanceHistory::class)->of($balance);
    expect($history['policy'])->toBe('Standard leave: 15 days a year, credited monthly (1.25 a month).')
        ->and(array_map(fn (array $e) => [$e['movement'], $e['change'], $e['balance']], $history['entries']))->toBe([['Credit', 1.25, 1.25], ['Credit', 1.25, 2.5], ['Taken off', -0.5, 2.0]])
        ->and($history['totals'])->toBe(['credited' => 2.5, 'taken off' => -0.5, 'balance' => 2.0]);

    Livewire::test(ListLeaveBalances::class)->assertTableActionVisible('history', $balance)->mountTableAction('history', $balance)->assertSet('mountedActions.0.name', 'history');
    $html = view('filament.leave.balance-history', $history)->render();
    expect($html)->toContain('Standard leave: 15 days a year')->toContain('Taken off')->toContain('Correction')->toContain('+1.25');
    expect(app(LeaveBalanceHistory::class)->of(LeaveBalance::query()->where('employee_id', $this->asha->id)->where('leave_type_id', $this->cl->id)->firstOrNew(['employee_id' => $this->asha->id, 'leave_type_id' => $this->cl->id, 'period_year' => 2026]))['policy'])
        ->toBe('Standard leave: Casual leave is not credited.');
});

it('offers both leave sheets under Upload on Leave balances', function () {
    Livewire::test(ListLeaveBalances::class)->assertSee('Opening leave balance upload')->assertSee('Leave balance upload');
});

it('reads a minus as Word or Excel may write it, and an accounting negative', function () {
    app(LeaveAdjustments::class)->adjust($this->asha, $this->cl, 4, 'Start');
    changeRun(changeUpload("Employee code,Date,Casual leave,Note\nEMP1,10-09-2026,−1,Typographic minus\nEMP1,10-09-2026,(0.5),Accounting negative\n"));

    expect(app(LeaveBalances::class)->balance($this->asha, $this->cl, 2026)->available())->toBe(2.5);
});
