<?php

use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Compensation\Services\CompensationChanges;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Compensation\Services\SalaryAssignments;
use App\Domain\Compensation\Services\StructureBuilder;
use App\Domain\Compensation\Services\StructureMatches;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Filament\Pages\SalaryStructureBuilder;
use App\Filament\Support\Compensation\SalaryChangeWizard;
use App\Filament\Support\StructureApplicabilitySchema;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
 * Owner, 2026-12-10: a salary structure can name particular employees. A named employee is covered whatever their
 * department, unit or grade, and the structure naming them comes before one that covers them by company or position.
 */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->company = payrollCompany();
    $this->preparer = tenantUser($this->tenant, ['compensation.configure', 'compensation.view']);
    $this->approver = tenantUser($this->tenant, ['compensation.approve', 'compensation.view']);
    $this->structures = app(CompensationStructures::class);
    $this->basic = SalaryComponent::query()->where('code', 'BASIC')->firstOrFail();
    $this->standard = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();
    $this->sales = Department::factory()->create(['name' => 'Sales']);
    $this->finance = Department::factory()->create(['name' => 'Finance']);

    $hire = function (?Department $department): Employee {
        $employee = employeeWithUser(null, ['task.view']);
        forceLifecycle($employee, LifecycleState::Active, ['joining_date' => '2025-01-01']);
        EmployeePosition::query()->where('employee_id', $employee->id)->update(['department_id' => $department?->id]);

        return $employee->refresh();
    };
    $this->rahul = $hire($this->finance);
    $this->asha = $hire($this->sales);
    $this->vikram = $hire($this->finance);
    // Fixed names: a generated name can carry an apostrophe ("O'Conner"), which the employee field's option data writes
    // as \u0027, so a text match on the page would miss it (seen in the full suite, 2026-12-16).
    foreach (['rahul' => ['Rahul', 'Sharma'], 'asha' => ['Asha', 'Rao'], 'vikram' => ['Vikram', 'Iyer']] as $key => [$first, $last]) {
        $this->{$key}->person->forceFill(['first_name' => $first, 'middle_name' => null, 'last_name' => $last, 'preferred_name' => null])->save();
        $this->{$key}->refresh();
    }

    // An approved structure from 1 Oct 2026, prepared and approved by two different people.
    $this->approved = function (string $name, array $who = []): SalaryStructure {
        $structure = $this->structures->create(['name' => $name, 'code' => str($name)->slug('_')->upper()->toString(), 'effective_from' => '2026-10-01', ...$who,
            'components' => [['salary_component_id' => $this->basic->id]]], $this->preparer);
        $version = $structure->versions()->sole();
        $this->structures->submit($version, $this->preparer);
        $this->structures->approve($version->refresh(), $this->approver);

        return $structure->refresh();
    };
});

it('covers a named employee whatever their position, and only them when nothing else narrows the structure', function () {
    $sales = ($this->approved)('Sales pay', ['company_id' => $this->company->id, 'applicability' => ['department_id' => [$this->sales->id]], 'employee_ids' => [$this->rahul->id]]);
    $named = ($this->approved)('Rahul pay', ['employee_ids' => [$this->rahul->id]]);
    $v = $sales->versionOn('2026-10-01');
    $only = $named->versionOn('2026-10-01');
    $finance = ['company_id' => $this->company->id, 'department_id' => $this->finance->id];

    expect($v->employeeIds())->toBe([$this->rahul->id])
        // Department Sales, plus Rahul (Finance) by name; Vikram (Finance) is not covered.
        ->and($v->appliesTo($finance, $this->rahul->id))->toBeTrue()
        ->and($v->mismatch($finance, $this->vikram->id))->toBe('department')
        ->and($v->appliesTo(['company_id' => $this->company->id, 'department_id' => $this->sales->id], $this->asha->id))->toBeTrue()
        // A name does not reach into another company.
        ->and($v->mismatch(['company_id' => Company::factory()->create()->id], $this->rahul->id))->toBe('company')
        // Named employees only.
        ->and($only->appliesTo($finance, $this->rahul->id))->toBeTrue()
        ->and($only->mismatch($finance, $this->vikram->id))->toBe(SalaryStructureVersion::NAMED_ONLY);

    // A salary on the structure: Rahul can have it, Vikram cannot, and the refusal says why.
    $actors = compensationActors();
    $propose = fn (Employee $employee, SalaryStructure $structure) => app(CompensationChanges::class)->propose($employee,
        ['change_type' => 'hire', 'effective_from' => '2026-10-01', 'salary_structure_id' => $structure->id, 'ctc_annual' => 600000, 'reason' => 'x'], $actors['proposer']);
    expect($propose($this->rahul, $sales)->salary_structure_id)->toBe($sales->id)
        ->and(fn () => $propose($this->vikram, $named))->toThrow(RuntimeException::class, 'RAHUL_PAY v1 is only for the employees it names')
        ->and(fn () => $propose($this->vikram, $sales))->toThrow(RuntimeException::class, "does not apply to this employee's department");
});

it('checks the names, keeps them on later versions and freezes them once submitted', function () {
    $other = Company::factory()->create(['name' => 'Other Co']);
    expect(fn () => $this->structures->create(['name' => 'Bad', 'code' => 'bad', 'employee_ids' => [999999]], $this->preparer))
        ->toThrow(RuntimeException::class, 'An employee the structure names does not exist')
        ->and(fn () => $this->structures->create(['name' => 'Bad', 'code' => 'bad', 'company_id' => $other->id, 'employee_ids' => [$this->rahul->id]], $this->preparer))
        ->toThrow(RuntimeException::class, 'works in another company; this structure is for Other Co');

    $structure = ($this->approved)('Leaders', ['employee_ids' => [$this->vikram->id, $this->rahul->id, $this->rahul->id]]);
    $v1 = $structure->versionOn('2026-10-01');
    expect($v1->employeeIds())->toBe(collect([$this->rahul->id, $this->vikram->id])->sort()->values()->all())
        ->and(fn () => $v1->update(['employee_ids' => [$this->asha->id]]))->toThrow(RuntimeException::class, 'Only a draft structure version is edited');

    $v2 = $this->structures->newVersion($structure, $this->preparer, '2027-01-01');
    expect($v2->employeeIds())->toBe($v1->refresh()->employeeIds())
        ->and($this->structures->updateDraft($v2, ['employee_ids' => [$this->asha->id]], $this->preparer)->employeeIds())->toBe([$this->asha->id])
        // A version that names nobody checksums as before.
        ->and($this->standard->versionOn('2026-10-01')->employeeIds())->toBe([]);
});

it('puts the structure naming the employee first, then the closest fit by position, their company, every company', function () {
    $companyWide = ($this->approved)('Company pay', ['company_id' => $this->company->id]);
    $sales = ($this->approved)('Sales pay', ['applicability' => ['department_id' => [$this->sales->id]]]);
    $named = ($this->approved)('Asha pay', ['employee_ids' => [$this->asha->id]]);
    $matches = app(StructureMatches::class);
    $order = fn (Employee $e) => array_map(fn ($m) => [$m->structure->name, $m->reason], $matches->for($e, '2026-10-01'));

    expect($order($this->asha))->toBe([
        ['Asha pay', 'Named for this employee'],
        ['Sales pay', 'For their department'],
        ['Company pay', 'For their company'],
        ['Standard structure', 'For every company'],
    ])->and($matches->best($this->asha, '2026-10-01')->structure->id)->toBe($named->id)
        ->and($matches->best($this->vikram, '2026-10-01')->structure->id)->toBe($companyWide->id);

    // Department and company beat department alone; a second structure naming Asha ties with the first.
    $salesHere = ($this->approved)('Sales here', ['company_id' => $this->company->id, 'applicability' => ['department_id' => [$this->sales->id]]]);
    ($this->approved)('Asha special', ['employee_ids' => [$this->asha->id]]);
    $carl = employeeWithUser(null, ['task.view']);
    EmployeePosition::query()->where('employee_id', $carl->id)->update(['department_id' => $this->sales->id]);
    $matches = app(StructureMatches::class);
    expect($matches->best($carl, '2026-10-01')->structure->id)->toBe($salesHere->id)
        ->and($matches->best($this->asha, '2026-10-01'))->toBeNull()
        ->and(fn () => $matches->choose($this->asha, '2026-10-01'))->toThrow(RuntimeException::class, 'Asha pay and Asha special apply to this employee equally (named for this employee): choose one.')
        ->and($matches->namedElsewhere([$this->asha->id, $this->rahul->id], $named->id, '2026-10-01'))->toBe(['Asha special' => [$this->asha->id]]);
});

it('assigns "the structure that applies" to each employee, one that names them first', function () {
    ($this->approved)('Rahul pay', ['employee_ids' => [$this->rahul->id]]);
    $assignments = app(SalaryAssignments::class);
    $input = ['change_type' => 'hire', 'effective_from' => '2026-10-01', 'salary_structure_id' => SalaryAssignments::APPLIES, 'ctc_mode' => 'amount', 'ctc_annual' => 600000, 'reason' => 'x'];
    $proposer = compensationActors()['proposer'];

    expect($assignments->check($this->rahul, $input, $proposer)['salary_structure_id'])->toBe(SalaryStructure::query()->where('name', 'Rahul pay')->value('id'))
        ->and($assignments->check($this->vikram, $input, $proposer)['salary_structure_id'])->toBe($this->standard->id);

    // The one-employee wizard lists the structures that fit first, each saying why, and starts on the one that wins.
    $options = SalaryChangeWizard::structureOptions($this->rahul, null, '2026-10-01');
    expect(array_values($options)[0])->toBe('Rahul pay — named for this employee')
        ->and(array_values($options)[1])->toBe('Standard structure — for every company');
});

it('takes the structure that applies when an upload leaves it blank for a first salary', function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $uploader = tenantUser($this->tenant, ['compensation.cycles', 'compensation.propose', 'compensation.view']);
    $this->actingAs($uploader);
    $named = ($this->approved)('Rahul pay', ['employee_ids' => [$this->rahul->id]]);
    ($this->approved)('Rahul other', ['employee_ids' => [$this->asha->id, $this->rahul->id]]);
    ($this->approved)('Asha pay', ['employee_ids' => [$this->asha->id]]);

    $imports = app(SalaryImports::class);
    $path = EmployeeImports::directory().'/'.uniqid().'.csv';
    Storage::disk('local')->put($path, "Employee code,Salary structure,Annual CTC,Effective from\n"
        ."{$this->vikram->employee_code},,600000,2026-10-01\n"
        ."{$this->asha->employee_code},,600000,2026-10-01\n"
        ."{$this->rahul->employee_code},Rahul pay,600000,2026-10-01\n");
    $import = $imports->inspect($imports->register($path, 'salaries.csv', $uploader));
    $rows = $imports->validate($imports->map($import, $import->mapping, []))->rows()->get()->keyBy('row_number');

    expect($rows[1]->errors)->toBeNull()
        ->and($rows[2]->errors[0])->toBe('Asha pay and Rahul other apply to this employee equally (named for this employee): give the salary structure (nothing is in force on 1 Oct 2026 to keep).')
        ->and($rows[3]->errors)->toBeNull();
    expect($named->id)->toBeInt();
});

it('names employees from the structure builder and reads them back', function () {
    $builder = app(StructureBuilder::class);
    $state = ['name' => 'Named staff', 'narrow_by' => [SalaryStructureVersion::EMPLOYEES], 'employee_ids' => [$this->rahul->id], 'effective_from' => '2026-10-01']
        + $builder->load($this->standard);
    $state['name'] = 'Named staff';
    $version = $builder->save($state, null, $this->preparer, false);

    expect($version->employeeIds())->toBe([$this->rahul->id])
        ->and($builder->load($version->structure)['narrow_by'])->toBe([SalaryStructureVersion::EMPLOYEES])
        ->and($builder->load($version->structure)['employee_ids'])->toBe([$this->rahul->id])
        ->and(StructureApplicabilitySchema::describe($version))->toBe('Every company · Employees: '.$this->rahul->refresh()->auditLabel())
        ->and(StructureApplicabilitySchema::describeState(['narrow_by' => [SalaryStructureVersion::EMPLOYEES], 'employee_ids' => [$this->rahul->id]]))->toBe('All companies · Employees: '.$this->rahul->auditLabel());

    // Unticking "Particular employees" clears the names.
    $again = $builder->save(['narrow_by' => []] + $builder->load($version->structure), $version->structure, $this->preparer, false);
    expect($again->employeeIds())->toBe([]);
});

it('offers "Particular employees" on the builder page, finds people by name, and warns when another structure names them', function () {
    Filament::getPanel('admin')->boot();
    ($this->approved)('Rahul pay', ['employee_ids' => [$this->rahul->id]]);
    $this->actingAs($this->preparer);
    $search = $this->rahul->person->first_name;

    expect(StructureApplicabilitySchema::employeeOptions($this->company->id, $search))->toHaveKey($this->rahul->id)
        ->and(StructureApplicabilitySchema::employeeOptions(Company::factory()->create()->id, $search))->toBe([]);

    Livewire::test(SalaryStructureBuilder::class, ['structureId' => $this->standard->id])->assertOk()
        ->call('goTo', 0)->assertSee('Particular employees')
        ->set('data.narrow_by', [SalaryStructureVersion::EMPLOYEES])->assertSee('Employees')
        ->set('data.employee_ids', [$this->rahul->id, $this->asha->id])
        ->call('goTo', 4)->assertSee('Employees: '.$this->rahul->auditLabel())->assertSee('Also named in Rahul pay')
        ->call('saveDraft')->assertNotified();

    expect($this->standard->versions()->getQuery()->where('status', 'draft')->sole()->employeeIds())
        ->toBe(collect([$this->rahul->id, $this->asha->id])->sort()->values()->all());
});

it('adds employees from codes pasted out of a spreadsheet, and one code shows the name with it', function () {
    Filament::getPanel('admin')->boot();
    $elsewhere = employeeWithUser(null, ['task.view']);
    $otherCompany = Company::factory()->create();
    EmployeePosition::query()->where('employee_id', $elsewhere->id)->update(['company_id' => $otherCompany->id]);
    $rahul = $this->rahul->refresh()->auditLabel();
    $asha = $this->asha->refresh()->auditLabel();

    // A column copied from Excel: one code a line (\r\n), any case, a repeat, a blank, a code that does not exist.
    $paste = "{$this->rahul->employee_code}\r\n".mb_strtolower($this->asha->employee_code)."\r\n\r\n{$this->rahul->employee_code}\r\nNOPE1\r\n{$elsewhere->employee_code}\r\n";
    expect(StructureApplicabilitySchema::pastedEmployees($paste, $this->company->id))->toBe([
        'added' => [$this->rahul->id => $rahul, $this->asha->id => $asha],
        'missing' => ['NOPE1'], 'elsewhere' => [$elsewhere->employee_code], 'left' => [],
    ])->and(array_keys(StructureApplicabilitySchema::pastedEmployees($paste, null)['added']))->toBe([$this->rahul->id, $this->asha->id, $elsewhere->id]);

    $this->actingAs($this->preparer);
    $page = Livewire::test(SalaryStructureBuilder::class, ['structureId' => $this->standard->id])->call('goTo', 0)
        ->set('data.company_id', $this->company->id)
        ->set('data.narrow_by', [SalaryStructureVersion::EMPLOYEES])->assertSee('Paste employee codes')
        ->set('data.employee_codes', $paste)
        ->assertNotified('Added 2 employees')
        // What could not be added stays in the box to fix.
        ->assertSet('data.employee_codes', "NOPE1\n{$elsewhere->employee_code}")
        ->assertSee($rahul)->assertSee($asha);
    expect(array_map('intval', $page->get('data.employee_ids')))->toBe([$this->rahul->id, $this->asha->id]);

    // One code: added, and its name shown with it to check.
    $page->set('data.employee_codes', $this->vikram->employee_code)
        ->assertNotified('Added '.$this->vikram->refresh()->auditLabel())->assertSet('data.employee_codes', '');
    expect(array_map('intval', $page->get('data.employee_ids')))->toBe([$this->rahul->id, $this->asha->id, $this->vikram->id]);

    // Searching by the full code puts that employee first.
    expect(array_key_first(StructureApplicabilitySchema::employeeOptions(null, $this->vikram->employee_code)))->toBe($this->vikram->id);
});
