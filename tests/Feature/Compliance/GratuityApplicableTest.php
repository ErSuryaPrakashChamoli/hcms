<?php

use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Support\GratuityDetermination;
use App\Domain\ComplianceReports\Services\ComplianceReports;
use App\Domain\ComplianceReports\Support\ReportPeriod;
use App\Domain\Employment\Actions\ChangeStatutoryApplicabilityAction;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Exit\Services\Exits;
use App\Domain\Exit\Services\FinalSettlements;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Services\EstablishmentAssignments;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\SalaryProposalPreview;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Support\Compensation\SalaryChangeWizard;
use App\Livewire\Compensation\CurrentSalary;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';
require_once __DIR__.'/../HroneParity/DataImport/Di4Helpers.php';
require_once __DIR__.'/ComplianceTestHelpers.php';

/*
| Owner, 2026-12-19: consultants held in HumIQ who are not employees stay out of gratuity. One switch on the person's
| statutory details, on for everyone unless switched off, read by the breakup, payroll, the settlement and the register.
*/

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->travelTo('2026-12-10 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    ['company' => $this->company, 'establishment' => $this->establishment] = complianceCompany();
    $this->establishment->update(['establishment_type' => 'factory']); // covered whatever its size
    $this->inCtc = fn (bool $in) => CompanyStatutoryProfile::query()->updateOrCreate(['company_id' => $this->company->id], ['gratuity_in_ctc' => $in] + CompanyStatutoryProfile::defaults());
    $this->out = fn ($employee) => app(ChangeStatutoryApplicabilityAction::class)->handle($employee, ['gratuity_applicable' => false], $this->hr, 'Consultant');
    $this->salary = function ($employee): array {
        app()->forgetInstance(SalaryProposalPreview::class);
        $employee = $employee->fresh();

        return app(SalaryProposalPreview::class)->for($employee, app(SalaryRevisions::class)->inForce($employee, today()));
    };
    $this->paid = fn ($employee) => collect(app(PayrollCalculator::class)->calculate($employee->fresh(), PayrollPeriod::for($this->company, 2026, 12))->lines)
        ->where('type', 'earning')->sum(fn ($l) => (float) ($l['basis']['full_month'] ?? $l['amount']));
});

it('gives a consultant the whole CTC where gratuity is part of it, on the breakup and in payroll alike', function () {
    ($this->inCtc)(true);
    $consultant = salariedEmployee(600000);
    $regular = salariedEmployee(600000);

    $before = ($this->salary)($consultant);
    $provision = $before['estimate']['gratuity']['amount'];
    expect($provision)->toBeGreaterThan(0.0)->and($before['estimate']['gratuity']['in_ctc'])->toBeTrue()
        ->and(($this->paid)($consultant))->toEqual($before['preview']['totals']['gross']);

    ($this->out)($consultant);
    $after = ($this->salary)($consultant);
    expect($after['estimate']['gratuity'])->toBeNull()
        ->and($after['preview']['totals']['gratuity'])->toBe(0.0)
        ->and($after['preview']['totals']['gross'])->toBeGreaterThan($before['preview']['totals']['gross'])
        ->and(abs($after['preview']['totals']['difference']))->toBeLessThanOrEqual(1.0)
        ->and(($this->paid)($consultant))->toEqual($after['preview']['totals']['gross']);

    // Nobody else changes.
    expect(($this->salary)($regular)['estimate']['gratuity']['amount'])->toBe($provision);
});

it('leaves a consultant\'s pay as it is and drops the provision where gratuity is over and above the CTC', function () {
    ($this->inCtc)(false);
    $consultant = salariedEmployee(600000);
    $before = ($this->salary)($consultant);
    ($this->out)($consultant);
    $after = ($this->salary)($consultant);

    expect($before['estimate']['gratuity']['in_ctc'])->toBeFalse()
        ->and($after['estimate']['gratuity'])->toBeNull()
        ->and($after['preview']['totals']['gross'])->toBe($before['preview']['totals']['gross']);
});

it('adds no gratuity to a consultant\'s full and final, and says why', function () {
    // Service long enough to be paid gratuity, under a version in force for the last day.
    $this->travelTo('2025-10-01 09:00:00');
    app(ComplianceRules::class)->forget();
    $settle = function (bool $applies) {
        $employee = salariedEmployee(600000);
        forceLifecycle($employee, LifecycleState::Active, ['joining_date' => '2018-04-01']);
        app(EstablishmentAssignments::class)->assign($employee, $this->establishment, '2020-01-01', 'Test assignment');
        $applies ?: ($this->out)($employee);
        $case = app(Exits::class)->initiate($employee->refresh(), 'resignation', 'Relocating', '2025-10-01', '2025-10-31', 30, $this->hr);

        return app(FinalSettlements::class)->calculate($case, $this->hr);
    };

    expect((float) $settle(true)->lines->firstWhere('code', 'GRATUITY')?->amount)->toBe(92307.69);

    $settlement = $settle(false);
    expect($settlement->lines->firstWhere('code', 'GRATUITY'))->toBeNull()
        ->and($settlement->inputs['gratuity']['status'])->toBe(GratuityDetermination::NOT_APPLICABLE)
        ->and(GratuityDetermination::describe($settlement->inputs['gratuity']))->toContain('Status: Does not apply')->toContain('Gratuity is switched off on the employee\'s statutory details.');
});

it('lists a consultant in the gratuity register with nothing accrued', function () {
    $regular = statutoryEmployee(240000, $this->establishment, '100200300601');
    $consultant = statutoryEmployee(240000, $this->establishment, '100200300602');
    ($this->out)($consultant);
    finalizedPayroll($this->company, 2026, 9, tenantUser($this->tenant, ['payroll.*', 'employee.*']), tenantUser($this->tenant, ['payroll.*', 'employee.*']));

    $sheet = firstSheet(app(ComplianceReports::class)->single($this->company, ReportPeriod::fromKey('FY:2026'), "gratuity_register|establishment|{$this->establishment->id}", $this->hr)['content']);
    $header = collect($sheet)->search(fn ($row) => ($row[0] ?? null) === 'Sl.');
    $rows = collect(array_slice($sheet, $header + 1))->filter(fn ($r) => is_numeric($r[0] ?? null))
        ->map(fn ($r) => array_combine($sheet[$header], array_pad($r, count($sheet[$header]), null)))->keyBy('Code');

    expect($rows[$consultant->employee_code]['Status'])->toBe('Does not apply')
        ->and($rows[$consultant->employee_code]['Gratuity on service so far'])->toBeEmpty()
        ->and($rows[$consultant->employee_code]['Nominee'])->toBeEmpty()
        ->and((float) $rows[$regular->employee_code]['Gratuity on service so far'])->toBeGreaterThan(0.0);
});

it('is switched off on the Statutory step, and an untouched switch writes nothing', function () {
    Filament::getPanel('admin')->boot();
    $employee = salariedEmployee(600000);
    $detail = fn () => EmployeeStatutoryDetail::query()->where('employee_id', $employee->id)->first();

    Livewire::test(EditEmployee::class, ['record' => $employee->id])
        ->assertSee('Gratuity applicable')->assertSet('data.statutory.gratuity_applicable', true)
        ->fillForm(['statutory.esic_applicable' => true, 'audit_reason' => 'ESI only'])->call('save')->assertHasNoFormErrors();
    expect($detail()->gratuity_applicable)->toBeNull();

    Livewire::test(EditEmployee::class, ['record' => $employee->id])
        ->fillForm(['statutory.gratuity_applicable' => false, 'audit_reason' => 'Consultant'])->call('save')->assertHasNoFormErrors();
    expect($detail()->gratuity_applicable)->toBeFalse()
        ->and(SalaryChangeWizard::statutoryDetails($employee->fresh())['gratuity'])->toBe('Does not apply')
        ->and(SalaryChangeWizard::statutoryFacts($employee->fresh())['Gratuity applicable'])->toBe('No');

    Livewire::test(CurrentSalary::class, ['ownerRecord' => $employee->fresh(), 'pageClass' => ViewEmployee::class])
        ->assertDontSee('data-gratuity-note', false)
        ->mountAction('reviseSalary')->assertMountedActionModalSee('Gratuity applicable');
});

it('is switched off for several people at once by the employee statutory upload', function () {
    $first = di4Employee();
    $second = di4Employee();
    $import = di4Run(di4Stage('employee_statutory', "Employee code,Gratuity applicable (yes/no)\n{$first->employee_code},no\n{$second->employee_code},No\n"));

    expect($import->error_count)->toBe(0)
        ->and(EmployeeStatutoryDetail::query()->whereIn('employee_id', [$first->id, $second->id])->pluck('gratuity_applicable')->all())->toBe([false, false]);
});
