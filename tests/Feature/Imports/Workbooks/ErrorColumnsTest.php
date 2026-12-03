<?php

use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Employment\Imports\Workbooks\ErrorColumns;
use App\Domain\Employment\Imports\Workbooks\WorkbookCatalogue;
use App\Domain\Employment\Imports\Workbooks\WorkbookImports;
use App\Domain\Employment\Imports\Workbooks\WorkbookReader;
use App\Domain\Employment\Imports\Workbooks\WorkbookWriter;
use App\Domain\Employment\Models\Employee;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Resolution\MasterResolver;
use App\Domain\People\Services\PersonMatcher;
use App\Domain\Platform\Services\FeatureFlags;
use App\Filament\Pages\DataImport;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/* Owner, 2026-12-03: mandatory headers stand out, each error has its own column to filter, last name is optional. */

beforeEach(function () {
    $this->travelTo('2026-12-03 10:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local', 'humiq.imports.workbooks.queue' => false]);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    app(FeatureFlags::class)->setForTenant($this->tenant, EmployeeImports::FEATURE, true, platformAdmin(), 'Data migration agreed');
    $this->mk = Company::factory()->create(['name' => 'MarkEdge', 'code' => 'MK']);
});

/** @param array<string, list<list<string>>> $sheets */
function ecUpload(array $sheets, string $mode = 'new', string $workbook = 'employees'): EmployeeImport
{
    $local = tempnam(sys_get_temp_dir(), 'ec').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($local);
    foreach (array_keys($sheets) as $i => $title) {
        ($i === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent())->setName($title);
        foreach ($sheets[$title] as $row) {
            $writer->addRow(Row::fromValues($row));
        }
    }
    $writer->close();

    return ecCheck($local, $mode, $workbook);
}

function ecCheck(string $local, string $mode = 'new', string $workbook = 'employees'): EmployeeImport
{
    $path = EmployeeImports::directory().'/'.uniqid('ec').'.xlsx';
    Storage::disk('local')->put($path, file_get_contents($local));
    $import = ImportTypes::register(WorkbookCatalogue::type($workbook), $path, 'people.xlsx', test()->hr, ['mode' => $mode]);
    app(WorkbookImports::class)->inspect($import);

    return app(WorkbookImports::class)->validate($import->refresh());
}

function ecErrors(EmployeeImport $import): string
{
    return app(WorkbookWriter::class)->errors($import, sys_get_temp_dir().'/'.uniqid('ecerr').'.xlsx');
}

/** @return list<list<string>> the rows of a worksheet of an error workbook, header first */
function ecRows(string $path, string $sheet): array
{
    $read = (new WorkbookReader)->read($path, sys_get_temp_dir(), 100)[$sheet];
    $file = fopen($read['csv'], 'rb');
    $rows = [];
    while (($row = fgetcsv($file, escape: '')) !== false) {
        $rows[] = array_slice($row, 0, -1); // the reader's own Sheet row
    }

    return $rows;
}

/** @return array<string, string> header => its background colour, as the file says */
function ecHeaderColours(string $path, string $sheet): array
{
    $zip = new ZipArchive;
    $zip->open($path);
    $workbook = simplexml_load_string($zip->getFromName('xl/workbook.xml'));
    $number = 0;
    foreach ($workbook->sheets->sheet as $i => $s) {
        $number++;
        if ((string) $s['name'] === $sheet) {
            break;
        }
    }
    $styles = simplexml_load_string($zip->getFromName('xl/styles.xml'));
    $xml = simplexml_load_string($zip->getFromName("xl/worksheets/sheet{$number}.xml"));
    $out = [];
    foreach ($xml->sheetData->row[0]->c as $cell) {
        $fill = (int) $styles->cellXfs->xf[(int) $cell['s']]['fillId'];
        $out[(string) $cell->is->t] = substr((string) $styles->fills->fill[$fill]->patternFill->fgColor['rgb'], -6);
    }

    return $out;
}

const EC_HEADER = ['Employee code', 'First name', 'Last name', 'Joining date', 'Company', 'Department', 'Designation', 'Work email'];

it('gives each error of a row its own column, the same kind of error always in the same one', function () {
    $import = ecUpload(['Employees' => [EC_HEADER,
        ['E1', 'Asha', 'Rao', '2026-04-01', 'MK', 'Nowhere', 'Nobody', 'not-an-email'],
        ['E2', 'Ravi', 'Kumar', '', 'MK', '', 'Nobody', 'ravi@mk.test'],
        ['E3', 'Meera', 'Iyer', '2026-04-01', 'MK', '', '', 'meera@mk.test'],
    ]]);
    [$header, $asha, $ravi] = $rows = ecRows(ecErrors($import), 'Employees');

    $errors = array_values(array_filter($header, fn (string $h) => str_starts_with($h, ErrorColumns::PREFIX)));
    expect($rows)->toHaveCount(3) // Meera's row is fine, so it is not listed
        ->and($errors)->toBe(['Error: Joining date', 'Error: Work email', 'Error: Department', 'Error: Designation'])
        ->and(array_slice($header, 0, 2))->toBe(['Sheet row', 'Row status'])
        ->and(array_slice($header, -8))->toBe(EC_HEADER);

    $asha = array_combine($header, $asha);
    $ravi = array_combine($header, $ravi);
    expect($asha['Error: Department'])->toContain("'Nowhere'")
        ->and($asha['Error: Designation'])->toContain("'Nobody'")
        ->and($asha['Error: Work email'])->toBe('Work email is not a valid email address.')
        ->and($asha['Error: Joining date'])->toBe('')
        ->and($ravi['Error: Joining date'])->toBe('Joining date is required.')
        ->and($ravi['Error: Designation'])->toContain("'Nobody'")
        ->and($ravi['Error: Department'])->toBe('')
        ->and($asha['First name'])->toBe('Asha');
});

it('puts a second error about the same column beside the first, and one about no column under Other', function () {
    $import = ecUpload(['Employees' => [[...EC_HEADER, 'Manager'],
        ['E1', 'Asha', 'Rao', '2026-04-01', 'MK', '', '', 'same@', 'E1'],
        ['E2', 'Ravi', 'Kumar', '2026-04-01', 'MK', '', '', 'same@', ''],
    ]]);
    [$header, $asha, $ravi] = ecRows(ecErrors($import), 'Employees');
    $asha = array_combine($header, $asha);
    $ravi = array_combine($header, $ravi);

    expect($ravi['Error: Work email'])->toBe('Work email is not a valid email address.')
        ->and($ravi['Error: Work email (2)'])->toContain('also appears in row')
        ->and($asha['Error: Work email (2)'])->toBe('')
        ->and($asha['Error: Other'])->toBe('An employee cannot report to themselves.');
});

it('says why a row without errors is listed', function () {
    $import = ecUpload([
        'Employees' => [EC_HEADER, ['E1', 'Asha', 'Rao', '2026-04-01', 'MK', '', '', '']],
        'Family members' => [['Employee code', 'Relation', 'Name'], ['E1', 'mother', 'Meera Rao']],
    ]);
    [$header, $row] = ecRows(ecErrors($import), 'Family members');
    $row = array_combine($header, $row);
    expect($row['Row status'])->toBe('Waits for an earlier worksheet')->and($row[ErrorColumns::NOTE])->not->toBe('');
});

it('switches filters on and keeps typed formulas as text', function () {
    $import = ecUpload(['Employees' => [EC_HEADER, ['E1', 'Asha', 'Rao', '', 'MK', "=VLOOKUP(K5,'[1]Joining Data'!A:B,2,0)", '', '']]]);
    $zip = new ZipArchive;
    $zip->open(ecErrors($import));
    $xml = $zip->getFromName('xl/worksheets/sheet2.xml');
    expect($xml)->toContain('<autoFilter ref="A1:')->not->toContain('<f>')->toContain('=VLOOKUP(K5');
});

it('darkens the headers that must be filled in, in the template and in the error workbook', function () {
    $dark = fn (array $colours) => array_keys(array_filter($colours, fn (string $c) => $c === '3F51B5'));

    $template = app(WorkbookWriter::class)->template('employees', $this->hr, sample: false, path: sys_get_temp_dir().'/'.uniqid('ectpl').'.xlsx');
    expect($dark(ecHeaderColours($template, 'Employees')))->toBe(['First name', 'Joining date', 'Company']);

    $row = ['E1', 'Asha', 'Rao', '', 'MK', '', '', 'bad'];
    expect($dark(ecHeaderColours(ecErrors(ecUpload(['Employees' => [EC_HEADER, $row]])), 'Employees')))->toBe(['First name', 'Joining date', 'Company'])
        // Updating people needs only the code that finds them.
        ->and($dark(ecHeaderColours(ecErrors(ecUpload(['Employees' => [EC_HEADER, $row]], 'update')), 'Employees')))->toBe(['Employee code']);

    // A file headed in the earlier way ("Company code") has the same columns dark under its own headings.
    $legacy = ecUpload(['Employees' => [['First name', 'Joining date', 'Company code', 'Work email'], ['Asha', '', 'MK', 'bad']]]);
    expect($dark(ecHeaderColours(ecErrors($legacy), 'Employees')))->toBe(['First name', 'Joining date', 'Company code']);
});

it('lists the mandatory columns of the employee upload on Data import', function () {
    $format = app(EmployeeImports::class)->format();
    $page = new DataImport;
    expect($page->requiredColumns($format))->toBe(['First name', 'Joining date', 'Company']);
    $page->intent = ['mode' => 'update'];
    expect($page->requiredColumns($format))->toBe(['Employee code']);
});

it('takes a corrected error workbook as it is, new or old', function () {
    $path = ecErrors(ecUpload(['Employees' => [EC_HEADER, ['E1', 'Asha', 'Rao', '2026-04-01', 'MK', '', '', 'bad']]]));
    $again = ecCheck($path);
    $sheet = $again->options['sheets']['Employees'];
    expect($sheet['problem'])->toBeNull()->and($sheet['warnings'])->toBe([])->and((int) $again->error_count)->toBe(1);

    // One downloaded before each error had its column; a worksheet's own Status column is still read.
    $old = ecUpload(['Levels' => [['Sheet row', 'Status', 'What to fix', 'Code', 'Name', 'Status'], ['7', 'Has errors', 'Name is required.', 'LV9', 'Nine', 'inactive']]], 'both', 'organisation');
    $child = EmployeeImport::query()->where('parent_id', $old->id)->where('sheet', 'Levels')->firstOrFail();
    expect($old->options['sheets']['Levels']['problem'])->toBeNull()
        ->and($child->headers)->toBe(['Code', 'Name', 'Status', 'Sheet row'])
        ->and($child->rows()->first()->data['Status'])->toBe('inactive')
        ->and((int) $child->create_count)->toBe(1);
});

it('adds people without a last name, with or without the column', function () {
    $import = ecUpload(['Employees' => [['Employee code', 'First name', 'Last name', 'Joining date', 'Company'],
        ['E1', 'Kumar Rahul', '', '2026-04-01', 'MK'], ['E2', 'Shaina', '', '2026-04-01', 'MK']]]);
    expect((int) $import->error_count)->toBe(0);
    app(WorkbookImports::class)->approve($import, $this->hr, 'Joiners');
    app(WorkbookImports::class)->start($import->refresh(), $this->hr);
    expect(Employee::query()->where('employee_code', 'E1')->firstOrFail()->person->full_name)->toBe('Kumar Rahul')
        ->and(Employee::query()->where('employee_code', 'E2')->firstOrFail()->person->last_name)->toBeNull();

    $without = ecUpload(['Employees' => [['Employee code', 'First name', 'Joining date', 'Company'], ['E3', 'Ilma', '2026-04-01', 'MK']]]);
    expect($without->options['sheets']['Employees']['problem'])->toBeNull()->and((int) $without->create_count)->toBe(1);
});

it('still notices someone already on file when one side has no last name', function () {
    $hire = fn (array $person, string $code) => app(HireEmployeeAction::class)->handle($person + ['date_of_birth' => '2001-09-05'], ['joining_date' => '2025-01-01', 'employee_code' => $code], ['company_id' => $this->mk->id]);
    $split = $hire(['first_name' => 'Sachin', 'middle_name' => 'Kumar', 'last_name' => 'Mishra'], 'B1');
    $whole = $hire(['first_name' => 'Nitin Kumar'], 'B2');
    $found = fn (string $first, ?string $last, string $dob = '2001-09-05') => app(PersonMatcher::class)
        ->candidates(array_filter(['first_name' => $first, 'last_name' => $last, 'date_of_birth' => $dob]))->pluck('employee_id')->all();

    expect($found('Sachin Kumar Mishra', null))->toBe([$split->id])
        ->and($found('sachin mishra', null))->toBe([$split->id])
        ->and($found('Sachin', 'Mishra'))->toBe([$split->id])
        ->and($found('Nitin', 'Kumar'))->toBe([$whole->id])
        ->and($found('Nitin Kumar', null))->toBe([$whole->id])
        ->and($found('Nitin', null))->toBe([])
        ->and($found('Sachin', 'Kumar'))->toBe([])
        ->and($found('Nitin Kumar', null, '2001-09-06'))->toBe([]);
});

it('finds a manager without a last name by full name, never by one word', function () {
    $hire = fn (array $person, string $code) => app(HireEmployeeAction::class)->handle($person, ['joining_date' => '2025-01-01', 'employee_code' => $code], ['company_id' => $this->mk->id]);
    $rahul = $hire(['first_name' => 'Kumar Rahul'], 'B1');
    $nitin = $hire(['first_name' => 'Nitin', 'middle_name' => 'Kumar'], 'B2');
    $hire(['first_name' => 'Shaina'], 'B3');
    $session = app(MasterResolver::class)->session($this->hr);

    expect($session->resolve('employee', 'kumar  rahul')->id)->toBe($rahul->id)
        ->and($session->resolve('employee', 'Nitin Kumar')->id)->toBe($nitin->id)
        ->and($session->resolve('employee', 'Shaina')->id)->toBeNull()
        ->and($session->resolve('employee', 'Rahul Kumar')->id)->toBeNull();
});
