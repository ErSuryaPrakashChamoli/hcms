<?php

use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\ImportCatalogue;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Leave\Imports\LeaveOpeningBalanceImports;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAccrual;
use App\Domain\Leave\Services\LeaveAdjustments;
use App\Domain\Leave\Services\LeaveBalances;
use App\Domain\Leave\Services\OpeningBalances;
use App\Domain\Organisation\Models\Company;
use App\Filament\Pages\DataImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;
use Livewire\Livewire;

require_once __DIR__.'/LeaveTestHelpers.php';

/* Owner, 2026-12-18: opening leave balances as one row per employee, a column per leave type and the date they are on. */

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

function openingUpload(string $csv): EmployeeImport
{
    $service = app(LeaveOpeningBalanceImports::class);
    $path = EmployeeImports::directory().'/'.uniqid().'.csv';
    Storage::disk('local')->put($path, $csv);
    $import = $service->register($path, 'opening.csv', auth()->user());
    $service->inspect($import);
    $service->map($import->refresh(), $import->refresh()->mapping);

    return $service->validate($import->refresh());
}

function openingRun(EmployeeImport $import): EmployeeImport
{
    $service = app(LeaveOpeningBalanceImports::class);
    $service->approve($import, auth()->user(), 'Go-live');

    return $service->run($import->refresh(), auth()->user());
}

it('gives a column to every leave type that holds a balance, after the code, name and date', function () {
    $rows = iterator_to_array(Reader::fromString(app(LeaveOpeningBalanceImports::class)->template())->getRecords(), false);

    expect($rows[0])->toBe(['Employee code', 'Employee name', 'Balance as on', 'Earned leave', 'Casual leave', 'Sick leave', 'Maternity leave',
        'Paternity leave', 'Bereavement leave', 'Restricted holiday', 'Note'])
        ->and($rows[1][0])->toBe('EMP1')->and($rows[1][1])->toBe('Asha Rao')->and($rows[1][2])->toBe('01-09-2026')
        ->and($rows[2][0])->toBe('EMP2');

    // The sample checks as it is: both rows go in.
    $sample = openingUpload(app(LeaveOpeningBalanceImports::class)->template());
    expect($sample->error_count)->toBe(0)->and($sample->create_count)->toBe(2);
});

it('posts the balances of a row on the date given, leaving blank leave types alone', function () {
    $import = openingUpload("Employee code,Employee name,Balance as on,Earned leave,Casual leave,Sick leave,Note\n"
        ."EMP1,Asha Rao,01-09-2026,12,4.5,,Go-live\n"
        ."EMP2,Ravi Kumar,2026-09-01,,,,\n"
        ."EMP2,Someone Else,01-09-2026,3,,,\n"
        ."NOPE,,01-09-2026,3,,,\n"
        ."EMP1,,31-02-2026,3,,,\n"
        ."EMP1,,01-09-2026,-1,,,\n");

    expect($import->create_count)->toBe(1)->and($import->skip_count)->toBe(1)->and($import->error_count)->toBe(4);
    $errors = $import->rows()->orderBy('row_number')->pluck('errors')->all();
    expect($errors[2][0])->toContain('is not EMP2')
        ->and($errors[3][0])->toContain('does not exist')
        ->and($errors[4][0])->toBe('Balance as on must be a date (DD-MM-YYYY or YYYY-MM-DD).')
        ->and($errors[5][0])->toContain('cannot be negative')
        ->and($import->rows()->where('row_number', 2)->first()->match['reason'])->toBe('No balance given.');

    openingRun($import);
    $balances = app(LeaveBalances::class);
    expect($balances->balance($this->asha, $this->el, 2026)->available())->toBe(12.0)
        ->and($balances->balance($this->asha, $this->cl, 2026)->available())->toBe(4.5)
        ->and(LeaveLedgerEntry::query()->where('employee_id', $this->asha->id)->where('type', 'opening')->pluck('entry_date')->map->toDateString()->unique()->all())->toBe(['2026-09-01'])
        ->and($import->rows()->where('row_number', 1)->value('result'))->toBe('Opening as on 1 Sep 2026: Earned leave 12, Casual leave 4.5');

    // A second file keeps what is on file exactly and replaces the rest.
    $again = openingUpload("Employee code,Balance as on,EL,CL,SL\nEMP1,01-09-2026,12,6,2\nEMP1,15/09/2026,20,,\n");
    expect($again->rows()->where('row_number', 1)->first()->match['reason'])->toBe('Replaces the balance as on 1 Sep 2026: Casual leave. Already on file as on 1 Sep 2026, kept: Earned leave.')
        ->and($again->rows()->where('row_number', 2)->first()->errors[0])->toContain('also in row 1');
});

it('replaces what the accrual credited up to the month of the date, and the policy credits from the next month', function () {
    leavePolicy(['EL' => ['days' => 12, 'accrual_frequency' => 'monthly']]);
    app(LeaveAccrual::class)->accrue($this->asha, '2026-09-25');
    app(LeaveAccrual::class)->accrue($this->ravi, '2026-09-25');
    $balances = app(LeaveBalances::class);
    expect($balances->balance($this->asha, $this->el, 2026)->available())->toBe(9.0); // January to September, one a month

    openingRun(openingUpload("Employee code,Balance as on,Earned leave\nEMP1,01-09-2026,5\n"));

    // Five as on 1 September: all nine credits, September's too, are counted in the five and gone from the figures.
    $balance = $balances->balance($this->asha, $this->el, 2026);
    expect($balance->available())->toBe(5.0)->and((float) $balance->opening)->toBe(5.0)->and((float) $balance->accrued)->toBe(0.0)->and((float) $balance->adjusted)->toBe(0.0)
        ->and(LeaveLedgerEntry::query()->where('employee_id', $this->asha->id)->where('accrual_key', 'opening-2026-on-1-before')->value('days'))->toBe('-9.00');

    // The daily accrual adds nothing until October.
    app(LeaveAccrual::class)->accrue($this->asha, '2026-09-25');
    expect($balances->balance($this->asha, $this->el, 2026)->available())->toBe(5.0);
    app(LeaveAccrual::class)->accrue($this->asha, '2026-10-02');
    expect($balances->balance($this->asha, $this->el, 2026)->available())->toBe(6.0);

    // Uploaded before any accrual ran: the back-fill skips the months before the date.
    $fresh = app(HireEmployeeAction::class)->handle(['first_name' => 'Meena', 'last_name' => 'Iyer'], ['joining_date' => '2025-01-01', 'employee_code' => 'EMP3'], ['company_id' => $this->asha->currentPosition->company_id]);
    app(OpeningBalances::class)->set($fresh, [$this->el->id => 5], '2026-09-01', 'Go-live');
    app(LeaveAccrual::class)->accrue($fresh, '2026-09-25');
    expect($balances->balance($fresh, $this->el, 2026)->available())->toBe(5.0);
});

it('keeps a start-of-year opening on top of the credits of the year, as before', function () {
    leavePolicy(['EL' => ['days' => 12, 'accrual_frequency' => 'monthly']]);
    app(LeaveAdjustments::class)->opening($this->asha, $this->el, 4, 2026, 'Carried from the old system');
    app(LeaveAccrual::class)->accrue($this->asha, '2026-09-25');

    expect(app(LeaveBalances::class)->balance($this->asha, $this->el, 2026)->available())->toBe(13.0);
});

it('runs as the Opening leave balance process of Data import', function () {
    $process = ImportCatalogue::find('time_office.opening_balance');
    $sample = iterator_to_array(Reader::fromString(ImportCatalogue::csv($process, true))->getRecords(), false);
    expect($process['type'])->toBe(LeaveOpeningBalanceImports::TYPE)
        ->and(array_slice($sample[0], 0, 4))->toBe(['Employee code', 'Employee name', 'Balance as on', 'Earned leave'])
        ->and(ImportTypes::modes(LeaveOpeningBalanceImports::TYPE))->toBeNull();

    $file = UploadedFile::fake()->createWithContent('balances.csv', "Employee code,Employee name,Balance as on,Earned leave,Casual leave\nEMP1,Asha Rao,01-09-2026,10,2\n");
    Livewire::withQueryParams(['process' => 'time_office.opening_balance'])->test(DataImport::class)
        ->assertSet('step', 2)->call('toPrepare')->assertSet('step', 3)->assertSee('Download sample file')
        ->fillForm(['file' => $file])->call('uploadAndCheck')->assertSet('step', 4)->assertSet('mappingError', null)
        ->fillForm(['reason' => 'Go-live balances'])->call('submit')->assertSee('Import finished');

    expect(app(LeaveBalances::class)->balance($this->asha, $this->el, 2026)->available())->toBe(10.0);
});

it('sets a wrong balance right when it is given again, whatever its date', function () {
    // As on the live server: an opening at the start of the year, monthly credits, and minus adjustments posted twice.
    leavePolicy(['SL' => ['days' => 15, 'accrual_frequency' => 'monthly']]);
    $sl = LeaveType::query()->where('code', 'SL')->firstOrFail();
    app(LeaveAdjustments::class)->opening($this->asha, $sl, 0.8, 2026, 'Old system');
    app(LeaveAccrual::class)->accrue($this->asha, '2026-09-25');
    app(LeaveAdjustments::class)->adjust($this->asha, $sl, -10, 'Correction', 2026, entryDate: '2026-09-10');
    app(LeaveAdjustments::class)->adjust($this->asha, $sl, -10, 'Correction', 2026, entryDate: '2026-09-10');
    $balances = app(LeaveBalances::class);
    expect($balances->balance($this->asha, $sl, 2026)->available())->toBe(-7.95);

    $import = openingUpload("Employee code,Balance as on,Sick leave\nEMP1,20-09-2026,9\n");
    expect($import->create_count)->toBe(1)
        ->and($import->rows()->first()->match['reason'])->toBe('Replaces the balance as on 1 Jan 2026: Sick leave.');
    openingRun($import);
    expect($balances->balance($this->asha, $sl, 2026)->available())->toBe(9.0);

    // The accrual adds nothing for the months before. A balance given again replaces it, on an earlier date too.
    app(LeaveAccrual::class)->accrue($this->asha, '2026-09-25');
    expect($balances->balance($this->asha, $sl, 2026)->available())->toBe(9.0);
    openingRun(openingUpload("Employee code,Balance as on,Sick leave\nEMP1,01-09-2026,7\n"));
    expect($balances->balance($this->asha, $sl, 2026)->available())->toBe(7.0);
});
