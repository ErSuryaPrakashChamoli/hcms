<?php

use App\Domain\Configuration\Applicability\ApplicabilitySelection;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Employment\Imports\Workbooks\ImportReferences;
use App\Domain\Employment\Imports\Workbooks\WorkbookCatalogue;
use App\Domain\Employment\Imports\Workbooks\WorkbookImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\EmploymentType;
use App\Domain\Organisation\Resolution\MasterResolver;
use App\Domain\Organisation\Resolution\Models\MasterReferenceMapping;
use App\Domain\Organisation\Resolution\ReferenceMappings;
use App\Domain\Organisation\Resolution\ResolutionRefusedException;
use App\Domain\Platform\Services\FeatureFlags;
use App\Filament\Pages\MasterImport;
use App\Livewire\Resolution\ReferenceReview;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
| Ask once (owner request 2026-12-03): an Employee Master whose employment type is a VLOOKUP asked 145 questions, one per
| row. A formula is read as the answer Excel shows; a name is one question whichever companies use it; and all the cells
| of a column with nothing usable in them (a formula with no answer, #N/A, NULL, blank) are one question.
*/

beforeEach(function () {
    $this->travelTo('2026-12-03 10:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local', 'humiq.imports.workbooks.queue' => false]);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    app(FeatureFlags::class)->setForTenant($this->tenant, EmployeeImports::FEATURE, true, platformAdmin(), 'Data migration agreed');

    $this->mk = Company::factory()->create(['name' => 'MarkEdge Technologies', 'code' => 'MK']);
    $this->fe = Company::factory()->create(['name' => 'FynnEdge Advisory', 'code' => 'FE']);
    $this->fullTime = EmploymentType::query()->where('code', 'FULL_TIME')->firstOrFail();
});

/** A formula as Excel saves it: its text and the answer it shows (null: never calculated; '#N/A': an error). */
function askFormula(string $formula, ?string $answer): string
{
    return "F|{$formula}|".($answer ?? 'NONE');
}

/**
 * An Employee Master upload with these people ([code, company, department, designation, employment type]), checked.
 *
 * @param  list<list<string>>  $people
 */
function askUpload(array $people, $user, array $headers = ['Company', 'Department', 'Designation', 'Employment type']): EmployeeImport
{
    $local = tempnam(sys_get_temp_dir(), 'ask').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($local);
    $writer->getCurrentSheet()->setName('Employees');
    $writer->addRow(Row::fromValues(['Employee code', 'First name', 'Last name', 'Joining date', ...$headers]));
    foreach ($people as $i => $cells) {
        $writer->addRow(Row::fromValues(['E'.(100 + $i), 'Person'.$i, 'Test', '2026-01-05', ...$cells]));
    }
    $writer->close();
    // OpenSpout cannot write a formula's saved answer, so the marked cells are rewritten as Excel writes them.
    $zip = new ZipArchive;
    $zip->open($local);
    $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $xml = preg_replace_callback('#<c r="([A-Z]+\d+)"([^>]*?) t="inlineStr"><is><t>F\|(.*?)\|(.*?)</t></is></c>#', function (array $m) {
        [$type, $value] = match (true) {
            $m[4] === 'NONE' => ['', ''],
            str_starts_with($m[4], '#') => [' t="e"', "<v>{$m[4]}</v>"],
            is_numeric($m[4]) => ['', "<v>{$m[4]}</v>"],
            default => [' t="str"', "<v>{$m[4]}</v>"],
        };

        return "<c r=\"{$m[1]}\"{$m[2]}{$type}><f>{$m[3]}</f>{$value}</c>";
    }, $xml, -1, $replaced);
    $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
    $zip->close();
    expect($replaced)->toBe(count(array_filter(array_merge([], ...$people), fn (string $c) => str_starts_with($c, 'F|'))));
    $path = EmployeeImports::directory().'/'.uniqid('ask').'.xlsx';
    Storage::disk('local')->put($path, file_get_contents($local));
    @unlink($local);

    $import = ImportTypes::register(WorkbookCatalogue::type('employees'), $path, 'joining.xlsx', $user, ['mode' => 'new']);
    app(WorkbookImports::class)->inspect($import);

    return app(WorkbookImports::class)->validate($import->refresh());
}

function askReview(EmployeeImport $import): Testable
{
    return Livewire::test(ReferenceReview::class, ['report' => $import->refresh()->options['references'] ?? [], 'scope' => 'employee_imports:'.$import->id, 'namesFirst' => true]);
}

/** Check the rows again after the choices, and list each employee row's action. */
function askAgain(EmployeeImport $import): array
{
    app(WorkbookImports::class)->validate($import->refresh());

    return EmployeeImport::query()->where('parent_id', $import->id)->where('sheet', 'Employees')->where('status', '!=', 'discarded')->firstOrFail()
        ->rows()->orderBy('row_number')->get()->map(fn ($r) => $r->action.($r->errors ? ': '.implode(' ', $r->errors) : ''))->all();
}

/** The only question of the review (as the screen lists it) for this master. */
function askQuestion(Testable $review, string $master): array
{
    $questions = array_values(array_filter($review->instance()->questions(), fn (array $q) => $q['master'] === $master && ! $review->instance()->empty($q)));
    expect($questions)->toHaveCount(1);

    return $questions[0];
}

it('reads a formula as the answer Excel shows, so a looked-up name is matched and nothing is asked', function () {
    $import = askUpload(array_map(fn (int $i) => ['MK', '', '', askFormula("VLOOKUP(K{$i},&apos;[1]Joining Data&apos;!\$B\$2:\$G\$872,6,0)", 'Full-time')], range(2, 21)), $this->hr);

    expect(WorkbookImports::names($import)['decide'])->toBe(0)
        ->and(array_unique(askAgain($import)))->toBe(['create']);
});

it('asks once for a whole column of formulas with no answer, #N/A, 0 and NULL, across companies, and one choice settles every row', function () {
    $bad = fn (int $i) => match ($i % 4) {
        0 => askFormula("VLOOKUP(K{$i},&apos;[1]Joining Data&apos;!\$B\$2:\$G\$872,6,0)", null),
        1 => askFormula("VLOOKUP(K{$i},&apos;[1]Joining Data&apos;!\$B\$2:\$G\$872,6,0)", '#N/A'),
        2 => askFormula("VLOOKUP(K{$i},&apos;[1]Joining Data&apos;!\$B\$2:\$G\$872,6,0)", '0'),
        default => 'NULL',
    };
    $import = askUpload(array_map(fn (int $i) => [$i % 2 ? 'MK' : 'FE', '', '', $bad($i)], range(2, 41)), $this->hr);

    expect(WorkbookImports::names($import))->toMatchArray(['decide' => 1, 'decide_rows' => 40, 'first' => true]);
    $review = askReview($import)->assertSee('Empty employment type')->assertSee('0 of 1 answered')->assertSee('Leave empty')
        ->assertDontSee('VLOOKUP')->assertDontSee('as new');
    $question = askQuestion($review, 'employment_type');
    expect($question['count'])->toBe(40)->and($question['company'])->toContain('MarkEdge Technologies')->toContain('FynnEdge Advisory');

    $review->assertSeeHtml("decide('{$question['key']}', {$this->fullTime->id})")
        ->call('decide', $question['key'], $this->fullTime->id)->assertSee('1 of 1 answered')->assertSee('All answered')
        ->call('apply')->assertDispatched('references-resolved')->assertNotified('Names settled: 1 matched to existing records');

    expect(array_unique(askAgain($import)))->toBe(['create']);
    app(WorkbookImports::class)->approve($import->refresh(), $this->hr, 'test');
    app(WorkbookImports::class)->start($import->refresh(), $this->hr);
    expect(Employee::query()->whereHas('currentPosition', fn ($q) => $q->where('employment_type_id', $this->fullTime->id))->count())->toBe(40);
});

it('leaves the column blank for every row with one choice', function () {
    $import = askUpload([['MK', '', '', '#N/A'], ['FE', '', '', '-'], ['MK', '', '', 'Full-time']], $this->hr);
    $review = askReview($import);
    $review->call('decide', askQuestion($review, 'employment_type')['key'], ReferenceReview::NONE)->assertSee('Leave empty')->assertSee('1 of 1 answered')
        ->call('apply')->assertNotified('Names settled: 1 left blank');

    expect(askAgain($import))->toBe(['create', 'create', 'create'])
        ->and(MasterReferenceMapping::query()->where('record_id', MasterReferenceMapping::LEFT_BLANK)->count())->toBe(2)
        ->and(WorkbookImports::names($import->refresh())['decide'])->toBe(0);
    app(WorkbookImports::class)->approve($import->refresh(), $this->hr, 'test');
    app(WorkbookImports::class)->start($import->refresh(), $this->hr);
    expect(Employee::query()->with('currentPosition')->orderBy('id')->get()->map(fn (Employee $e) => $e->currentPosition->employment_type_id)->all())->toBe([null, null, $this->fullTime->id]);
});

it('asks once for a blank company, which cannot be left blank, and keeps the rows in error until it is settled', function () {
    $import = askUpload([['', '', '', 'Full-time'], ['', '', '', 'Full-time'], ['MK', '', '', 'Full-time']], $this->hr);
    expect(WorkbookImports::names($import)['decide'])->toBe(1)
        ->and(askAgain($import))->toBe(['error: Company is required.', 'error: Company is required.', 'create']);

    $review = askReview($import)->assertSee('Empty company')->assertDontSee('Leave empty');
    $key = askQuestion($review, 'company')['key'];
    $review->call('decide', $key, ReferenceReview::NONE)->assertSet('decision', [])
        ->call('decide', $key, $this->fe->id)->call('apply');
    expect(askAgain($import))->toBe(['create', 'create', 'create']);
});

it('keeps empty cells of optional columns empty without asking, and fills them all when the person chooses', function () {
    $import = askUpload([['MK', '', '', ''], ['FE', '', '', ''], ['MK', '', '', 'Full-time']], $this->hr);
    expect(WorkbookImports::names($import))->toMatchArray(['decide' => 0, 'first' => false])
        ->and(askAgain($import))->toBe(['create', 'create', 'create']);

    $review = askReview($import)->assertSee('Fill empty cells')->assertSee('Nothing left to answer');
    $empty = collect($review->instance()->empties())->firstWhere('master', 'employment_type');
    expect($empty['count'])->toBe(2);
    $review->call('pick', $empty['key'])->set("decision.{$empty['key']}", (string) $this->fullTime->id)->assertSee('1 empty column to fill')->call('apply');

    askAgain($import);
    app(WorkbookImports::class)->approve($import->refresh(), $this->hr, 'test');
    app(WorkbookImports::class)->start($import->refresh(), $this->hr);
    expect(Employee::query()->whereHas('currentPosition', fn ($q) => $q->where('employment_type_id', $this->fullTime->id))->count())->toBe(3);
});

it('asks once for a name several companies use, and adds or matches it in each of them', function () {
    $financeMk = Department::factory()->create(['name' => 'Finance', 'code' => 'FIN', 'company_id' => $this->mk->id]);
    $financeFe = Department::factory()->create(['name' => 'Finance', 'code' => 'FE-FIN', 'company_id' => $this->fe->id]);
    $people = [];
    foreach ([['MK', 'Growth'], ['FE', 'Growth'], ['MK', 'Accounts'], ['FE', 'Accounts']] as [$company, $department]) {
        $people[] = [$company, $department, 'Solution Architect', 'Full-time'];
    }
    $import = askUpload($people, $this->hr);
    expect(WorkbookImports::names($import)['decide'])->toBe(3); // Growth, Accounts, Solution Architect

    $review = askReview($import)->assertSee('0 of 3 answered')->assertSee('Answer per company');
    $key = fn (string $name) => collect($review->instance()->questions())->firstWhere('supplied', $name)['key'];
    $review->assertSeeHtml("decide('{$key('Accounts')}', {$financeMk->id})")->assertDontSeeHtml("decide('{$key('Accounts')}', {$financeFe->id})")->assertDontSee('· only')
        ->call('decide', $key('Accounts'), $financeMk->id)->assertSee('Finance, each company’s own')
        ->call('decide', $key('Growth'), ReferenceReview::NEW)->assertSee('New department: Growth')->assertSeeInOrder(['New department: Growth', 'Added in'])
        ->call('decide', $key('Solution Architect'), ReferenceReview::NEW)
        ->assertSee('3 of 3 answered')->assertSee('Also adds 2 departments and 1 designation')->call('apply')->assertNotified('Names settled: 3 added as new, 1 matched to existing records');

    expect(askAgain($import))->toBe(['create', 'create', 'create', 'create'])
        ->and(Department::query()->where('name', 'Growth')->pluck('company_id')->sort()->values()->all())->toBe([$this->mk->id, $this->fe->id])
        ->and(Designation::query()->where('name', 'Solution Architect')->count())->toBe(1)
        ->and(MasterReferenceMapping::query()->where('value', 'Accounts')->pluck('record_id', 'company_id')->all())->toBe([$this->mk->id => $financeMk->id, $this->fe->id => $financeFe->id]);
});

it('splits a question only where one company has no such record, or when the person answers each company separately', function () {
    $legal = Department::factory()->create(['name' => 'Legal', 'code' => 'LEG', 'company_id' => $this->mk->id]);
    $import = askUpload([['MK', 'Counsel Desk', '', 'Full-time'], ['FE', 'Counsel Desk', '', 'Full-time']], $this->hr);
    $review = askReview($import);
    $question = askQuestion($review, 'department');

    $review->assertSee('Legal · only MarkEdge Technologies')
        ->call('decide', $question['key'], $legal->id)
        ->assertSee('1 of 2 answered')->assertSee('One answer for all companies');
    expect($review->get('decision'))->toHaveCount(1);

    $review->call('joinUp', $question['key'])->assertSet('decision', [])->assertSee('0 of 1 answered')
        ->call('splitUp', $question['key'])->assertSee('0 of 2 answered');
    $keys = collect($review->instance()->questions())->where('master', 'department')->pluck('key', 'company');
    $review->call('decide', $keys['MarkEdge Technologies'], $legal->id)->call('decide', $keys['FynnEdge Advisory'], ReferenceReview::NEW)
        ->assertSee('2 of 2 answered')->call('apply');

    expect(askAgain($import))->toBe(['create', 'create'])
        ->and(Department::query()->where('name', 'Counsel Desk')->pluck('company_id')->all())->toBe([$this->fe->id]);
});

it('never takes a real code or name for a placeholder, and never remembers what blank cells meant', function () {
    EmploymentType::query()->create(['code' => 'NA', 'name' => 'North America staff', 'status' => 'active']);
    expect(askAgain(askUpload([['MK', '', '', 'NA']], $this->hr)))->toBe(['create'])
        ->and(ImportReferences::saysNothing('#REF!'))->toBeTrue()->and(ImportReferences::saysNothing('#DIV/0!'))->toBeTrue()->and(ImportReferences::saysNothing('n/a'))->toBeTrue()
        ->and(ImportReferences::saysNothing('Full-time'))->toBeFalse()->and(ImportReferences::saysNothing('#1 Team'))->toBeFalse();

    app(MasterResolver::class)->session($this->hr, 'employee_imports:1');
    app(ReferenceMappings::class)->map($this->hr, 'employment_type', '(blank) Employment type', $this->fullTime->id, null, null, remember: true);
})->throws(ResolutionRefusedException::class, 'never remembered');

it('refuses a formula with no answer in a text column instead of keeping the formula as the value', function () {
    $import = askUpload([['MK', askFormula('VLOOKUP(A2,Names!A:B,2,0)', null)]], $this->hr, ['Company', 'Middle name']);
    expect(askAgain($import)[0])->toContain('Middle name holds a formula with no answer');
});

it('does not ask about blank cells when only existing employees are updated', function () {
    $path = EmployeeImports::directory().'/u.csv';
    Storage::disk('local')->put($path, "Employee code,Company,Employment type\nE900,,\n");
    $import = app(EmployeeImports::class)->register($path, 'u.csv', $this->hr);
    $import = app(EmployeeImports::class)->inspect($import);
    $import = app(EmployeeImports::class)->map($import, $import->mapping, ['mode' => 'update']);
    expect(app(EmployeeImports::class)->validate($import)->options)->not->toHaveKey('references');
});

it('gives every button its real key: a browser cannot run an unread @js()', function () {
    $review = askReview(askUpload([['MK', 'Growth', '', '#N/A'], ['MK', 'Growth', '', '']], $this->hr));
    $growth = askQuestion($review, 'department')['key'];
    $blank = askQuestion($review, 'employment_type')['key'];
    $review->assertDontSeeHtml('@js(')->assertSeeHtml("decide('{$growth}', 'new')")->assertSeeHtml("decide('{$blank}', 'none')")->call('show', 'department')->call('decide', $growth, ReferenceReview::NEW)->assertSeeHtml("decideAll('department', 'clear')");
});

/*
| Every name is asked until it is settled (owner request 2026-12-03): after some names were applied the page went on to the
| rows, so "Employment type 'Confirmed' does not exist" was only a row error. One answer must change every Confirmed row.
*/

/** The whole page, as a person uses it: the choices of its review are applied and the page checks the rows again. */
function askPage(EmployeeImport $import): Testable
{
    return Livewire::test(MasterImport::class, ['upload' => $import->id]);
}

function askApply(Testable $page, EmployeeImport $import, Testable $review): Testable
{
    $review->call('apply')->assertDispatched('references-resolved', scope: 'employee_imports:'.$import->id, applied: true);

    return $page->dispatch('references-resolved', scope: 'employee_imports:'.$import->id, key: '', applied: true);
}

it('asks for Confirmed on one line and one answer changes every row to Full-time', function () {
    $import = askUpload([['MK', '', '', 'Confirmed'], ['FE', '', '', 'Confirmed'], ['MK', '', '', 'Confirmed']], $this->hr);
    $page = askPage($import)->assertSee('1 name needs your answer')->assertSee('Confirmed')->assertDontSee('mu-sheets-title');
    $review = askReview($import);
    $key = askQuestion($review, 'employment_type')['key'];
    $review->assertSeeHtml("decide('{$key}', {$this->fullTime->id})") // every employment type is there to click
        ->call('decide', $key, $this->fullTime->id)->assertSee('Save and check the rows')->assertDontSee('Skip for now');
    askApply($page, $import, $review)->assertSee('Every row checked out')->assertSee('Approve and import 3');

    app(WorkbookImports::class)->approve($import->refresh(), $this->hr, 'test');
    app(WorkbookImports::class)->start($import->refresh(), $this->hr);
    expect(Employee::query()->whereHas('currentPosition', fn ($q) => $q->where('employment_type_id', $this->fullTime->id))->count())->toBe(3);
});

it('keeps asking for the names that are left after some were applied', function () {
    $import = askUpload([['MK', '', 'Executive -MIS', 'Confirmed'], ['MK', '', 'Sourcing Expert', 'Confirmed']], $this->hr);
    $page = askPage($import)->assertSee('3 names need your answer');
    $review = askReview($import)->call('decideAll', 'designation', 'new');
    askApply($page, $import, $review)->assertSee('1 name needs your answer')->assertDontSee('mu-sheets-title');
    expect(WorkbookImports::names($import->refresh()))->toMatchArray(['decide' => 1, 'decide_rows' => 2, 'first' => true]);

    $review = askReview($import);
    $review->call('decide', askQuestion($review, 'employment_type')['key'], $this->fullTime->id);
    askApply($page, $import, $review)->assertSee('Every row checked out');
});

it('asks for names only a later check could find: those of a company that had to be matched first', function () {
    $import = askUpload([['Markedge Tech Pvt Ltd', 'Growth', '', 'Full-time'], ['Markedge Tech Pvt Ltd', 'Growth', '', 'Confirmed']], $this->hr);
    $page = askPage($import);
    $review = askReview($import);
    $review->call('decide', askQuestion($review, 'company')['key'], $this->mk->id)
        ->call('decide', askQuestion($review, 'employment_type')['key'], $this->fullTime->id);
    askApply($page, $import, $review)->assertSee('1 more name needs your answer')->assertSee('Growth');

    $review = askReview($import->refresh());
    $review->call('decide', askQuestion($review, 'department')['key'], ReferenceReview::NEW);
    askApply($page, $import, $review)->assertSee('Every row checked out');
});

it('says why a choice was refused, after the rows were checked again', function () {
    $import = askUpload([['MK', '', 'Executive -MIS', 'Confirmed']], $this->hr);
    $page = askPage($import);
    $review = askReview($import)->call('decideAll', 'designation', 'new');
    $review->call('decide', $key = askQuestion($review, 'employment_type')['key'], 999999);
    askApply($page, $import, $review)->assertSee('needs your answer');
    askReview($import)->assertSee('You cannot use that employment type here.')->call('decide', $key, $this->fullTime->id)->call('apply')->assertHasNoErrors();
    askReview($import)->assertDontSee('You cannot use that employment type here.');
});

it('asks for a record another company has, instead of sending the person back to the file', function () {
    Department::factory()->create(['name' => 'Growth', 'code' => 'GROWTH', 'company_id' => $this->mk->id]);
    $sales = Department::factory()->create(['name' => 'Sales', 'code' => 'SAL', 'company_id' => $this->fe->id]);
    $import = askUpload([['FE', 'Growth', '', 'Full-time'], ['FE', 'Growth', '', 'Full-time']], $this->hr);
    expect(WorkbookImports::names($import))->toMatchArray(['decide' => 1, 'decide_rows' => 2, 'fix' => 0, 'first' => true]);

    $review = askReview($import)->assertSee('Only another company has it.')->assertSee('Add “Growth” as new');
    $question = askQuestion($review, 'department');
    expect($question['candidates'])->toBe([]);
    $review->call('decide', $question['key'], $sales->id)->call('apply');
    expect(askAgain($import))->toBe(['create', 'create']);
});

it('lets the person go on without a name, offers it on the rows, and still asks about a new one', function () {
    $import = askUpload([['MK', '', '', 'Confirmed'], ['MK', '', '', 'Full-time']], $this->hr);
    $page = askPage($import)->dispatch('references-skipped', scope: 'employee_imports:'.$import->id)
        ->assertSee('1 name is not matched')->assertSee('Match it now')->assertSee('mu-sheets-title');
    expect(WorkbookImports::names($import->refresh())['first'])->toBeFalse();

    // Another name turns up: it was never asked, so it is.
    $sheet = EmployeeImport::query()->where('parent_id', $import->id)->firstOrFail();
    $row = $sheet->rows()->where('row_number', 2)->firstOrFail();
    $row->update(['data' => ['Employment type' => 'Permanent'] + $row->data]);
    app(WorkbookImports::class)->validate($import->refresh());
    expect(WorkbookImports::names($import->refresh()))->toMatchArray(['decide' => 2, 'first' => true]);

    $page->dispatch('references-skipped', scope: 'employee_imports:'.$import->id)->call('matchNames')->assertSee('2 names need your answer');
    expect(WorkbookImports::names($import->refresh())['first'])->toBeTrue();
});

it('asks again for an upload whose names were passed over before this change', function () {
    $import = askUpload([['MK', '', '', 'Confirmed']], $this->hr);
    $import->update(['options' => ['names_done' => true] + $import->options]);
    expect(WorkbookImports::names($import->refresh())['first'])->toBeTrue();
});

/*
| Easy to match (owner request 2026-12-03): the answers are there to click, kinds of names one at a time, a long list found by
| typing, and a record that only needs switching on for the company is one click too.
*/

it('switches a shared record on for the company that names it, with one click, and only for a person who may', function () {
    $analyst = Designation::factory()->create(['name' => 'Analyst', 'code' => 'AN']);
    app(EntityApplicability::class)->apply($analyst, ApplicabilitySelection::single($this->mk->id), $this->hr, 'MarkEdge only');
    $import = askUpload([['FE', '', 'Analyst', 'Full-time'], ['FE', '', 'Analyst', 'Full-time'], ['MK', '', 'Analyst', 'Full-time']], $this->hr);
    expect(WorkbookImports::names($import))->toMatchArray(['decide' => 1, 'decide_rows' => 2]);

    $review = askReview($import)->assertSee('Not switched on for FynnEdge Advisory.')->assertSee('Use it in FynnEdge Advisory too')->assertDontSee('as new');
    $key = askQuestion($review, 'designation')['key'];
    $review->call('decide', $key, ReferenceReview::SHARE)->assertSee('Also switches on 1 designation for another company')
        ->call('apply')->assertNotified('Names settled: 1 switched on for the company');
    expect(app(EntityApplicability::class)->reach($analyst->refresh()))->toBe([$this->mk->id, $this->fe->id])
        ->and(Designation::query()->where('name', 'Analyst')->count())->toBe(1)
        ->and(askAgain($import))->toBe(['create', 'create', 'create']);
});

it('does not offer to switch a record on to a person who may not change where it applies', function () {
    $analyst = Designation::factory()->create(['name' => 'Analyst', 'code' => 'AN']);
    app(EntityApplicability::class)->apply($analyst, ApplicabilitySelection::single($this->mk->id), $this->hr, 'MarkEdge only');
    $import = askUpload([['FE', '', 'Analyst', 'Full-time']], $this->hr);
    $this->actingAs($viewer = tenantUser($this->tenant, ['organisation.view', 'employee.view']));

    $review = askReview($import)->assertDontSee('Use it in FynnEdge Advisory too');
    $review->call('decide', askQuestion($review, 'designation')['key'], ReferenceReview::SHARE)->assertSet('decision', []);
    expect(fn () => app(ReferenceMappings::class)->share($viewer, 'designation', $analyst->id, [$this->fe->id]))->toThrow(ResolutionRefusedException::class)
        ->and(app(EntityApplicability::class)->reach($analyst->refresh()))->toBe([$this->mk->id]);
});

it('shows one kind of name at a time, moves on to the next name that waits, and never replaces an answer in bulk', function () {
    $import = askUpload([['MK', 'Growth', 'Maker', 'Confirmed'], ['MK', 'Talent', 'Maker', 'Confirmed']], $this->hr);
    $review = askReview($import)->assertSee('All names')->assertSeeInOrder(['Department', 'Designation', 'Employment type']);
    $key = fn (string $name) => collect($review->instance()->questions())->firstWhere('supplied', $name)['key'];

    $review->call('show', 'department')->assertSet('kind', 'department')->assertSee('Growth')->assertDontSee('Confirmed')
        ->call('decide', $key('Growth'), ReferenceReview::NEW)->assertDispatched('pos-match-answered', key: $key('Growth'), next: $key('Talent'))
        ->call('decide', $key('Talent'), ReferenceReview::NEW)->assertDispatched('pos-match-answered', key: $key('Talent'), next: null)
        ->call('show', 'nonsense')->assertSet('kind', '')
        ->call('decide', $key('Confirmed'), $this->fullTime->id)->call('decideAll', '*', 'new');
    expect($review->get('decision')[$key('Confirmed')])->toBe($this->fullTime->id)->and($review->get('decision')[$key('Maker')])->toBe(ReferenceReview::NEW);
    expect(fn () => $review->set('kind', 'department'))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('finds a record of a long list by typing, also one that is not listed at first', function () {
    foreach (range(1, 80) as $i) {
        Designation::factory()->create(['name' => sprintf('Role %03d', $i), 'code' => 'R'.$i]);
    }
    $import = askUpload([['MK', '', 'Zebra keeper', 'Full-time']], $this->hr);
    $review = askReview($import)->assertSee('designations')->assertDontSee('Role 001');
    $key = askQuestion($review, 'designation')['key'];
    $review->call('pick', $key)->assertSee('Role 001')->assertDontSee('Role 079')->assertSee('Type to find the rest')
        ->set('search', 'role 079')->assertSee('Role 079')->assertDontSee('Role 001')
        ->set('search', 'nobody')->assertSee('Nothing found')
        ->call('decide', $key, Designation::query()->where('name', 'Role 079')->value('id'))->assertSet('search', '')->assertSet('picking', null)->assertSee('Role 079 (R79)');
    $review->call('apply');
    expect(askAgain($import))->toBe(['create']);
});

it('finds a person by name or code among those the person may see', function () {
    $mine = Employee::factory()->create(['employee_code' => 'MGR7']);
    $mine->person->update(['first_name' => 'Meera', 'last_name' => 'Kapoor']);
    $session = app(MasterResolver::class)->session($this->hr, 'employee_imports:77');
    $session->resolve('employee', 'Nobody Known', sheet: 'Employees', row: 2, column: 'Reporting manager');
    $review = Livewire::test(ReferenceReview::class, ['report' => $session->report()->toArray(), 'scope' => 'employee_imports:77']);
    $key = $review->instance()->questions()[0]['key'];

    $review->call('pick', $key)->assertSee('Type a name or an employee code.')->assertDontSee('Meera')
        ->set('search', 'meera kap')->assertSee('Meera Kapoor')->set('search', 'mgr7')->assertSee('Meera Kapoor')->set('search', '%')->assertDontSee('Meera Kapoor')
        ->call('decide', $key, $mine->id)->assertSee('Meera Kapoor (MGR7)')->call('apply')->assertNotified('Names settled: 1 matched to existing records');

    $outsider = tenantUser($this->tenant, ['employee.view']);
    app(AccessScopes::class)->assign($outsider, ['company' => [$this->fe->id]], 'FynnEdge only');
    $this->actingAs($outsider->fresh());
    $mine->currentPosition?->update(['company_id' => $this->mk->id]);
    Livewire::test(ReferenceReview::class, ['report' => $session->report()->toArray(), 'scope' => 'employee_imports:78'])
        ->call('pick', $key)->set('search', 'meera')->assertDontSee('Meera Kapoor');
});
