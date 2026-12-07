<?php

use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationChanges;
use App\Domain\Compensation\Services\CompensationCycles;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Domain\Configuration\Services\SetupCatalogue;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/* Owner, 2026-12-07: a change of pay needs four people (default) or, when the organisation chooses, two. */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = payrollCompany();
    $this->uploader = tenantUser($this->tenant, ['compensation.cycles', 'compensation.propose', 'compensation.review', 'compensation.approve', 'compensation.execute', 'compensation.view']);
    $this->second = tenantUser($this->tenant, ['compensation.review', 'compensation.approve', 'compensation.execute', 'compensation.view']);
    $this->actingAs($this->uploader);
    $this->employee = employeeWithUser(null, ['task.view']);
    forceLifecycle($this->employee, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $this->inForce = fn (Employee $e) => (float) EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->active()->where('employee_id', $e->id)->effectiveOn('2026-10-15')->value('ctc_annual');
    $this->uploadCycle = function (): CompensationCycle {
        $imports = app(SalaryImports::class);
        $path = EmployeeImports::directory().'/'.uniqid().'.csv';
        Storage::disk('local')->put($path, "Employee code,Salary structure,Annual CTC,Effective from,CONV\n{$this->employee->employee_code},STANDARD,600000,2026-10-01,1600\n");
        $import = $imports->inspect($imports->register($path, 'consultants.csv', $this->uploader));
        $import = $imports->run($imports->approve($imports->validate($imports->map($import, $import->mapping)), $this->uploader, 'Consultants'), $this->uploader);

        return CompensationCycle::query()->findOrFail($import->options['compensation_cycle_id']);
    };
});

it('needs four different people by default', function () {
    expect(CompensationDuties::people())->toBe(4);
    $cycles = app(CompensationCycles::class);
    $cycle = ($this->uploadCycle)();
    $cycles->submit($cycle, $this->uploader);
    $cycles->review($cycle->refresh(), $this->second);

    expect(fn () => $cycles->approve($cycle->refresh(), $this->second))->toThrow(RuntimeException::class, 'The reviewer of a compensation cycle cannot approve it.')
        ->and(CompensationDuties::mayAct($this->second->id, $this->uploader->id, [$this->second->id]))->toBeFalse();
});

it('lets one other person review, approve and execute a salary upload when the organisation asks for two', function () {
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);
    $cycles = app(CompensationCycles::class);
    $cycle = ($this->uploadCycle)();

    $cycles->submit($cycle, $this->uploader);
    // The uploader still never decides their own upload, whatever permissions they hold.
    expect(fn () => $cycles->review($cycle->refresh(), $this->uploader))->toThrow(RuntimeException::class, 'preparer');

    $cycles->review($cycle->refresh(), $this->second);
    expect(CompensationDuties::mayAct($this->second->id, $this->uploader->id, [$this->second->id]))->toBeTrue()
        ->and(CompensationDuties::mayAct($this->uploader->id, $this->uploader->id))->toBeFalse();
    $cycles->approve($cycle->refresh(), $this->second);
    $cycles->execute($cycle->refresh(), $this->second);

    expect($cycle->refresh()->status)->toBe('executed')
        ->and([(int) $cycle->reviewed_by, (int) $cycle->approved_by, (int) $cycle->executed_by])->toBe(array_fill(0, 3, $this->second->id))
        ->and(($this->inForce)($this->employee))->toBe(600000.0);
});

it('lets one other person take a single salary change through, and offers it to them in the approval centre', function () {
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);
    $changes = app(CompensationChanges::class);
    $structure = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();
    $change = $changes->propose($this->employee, ['change_type' => 'hire', 'effective_from' => '2026-10-01', 'salary_structure_id' => $structure->id, 'ctc_annual' => 480000, 'component_values' => ['CONV' => 1600], 'reason' => 'Consultant'], $this->uploader);
    $changes->submit($change, $this->uploader);

    expect(fn () => $changes->review($change->refresh(), $this->uploader))->toThrow(RuntimeException::class, 'The proposer of a compensation change cannot review it.');
    $changes->review($change->refresh(), $this->second);

    $item = app(ApprovalCenter::class)->find($this->second, 'compensation:'.$change->id);
    expect($item)->not->toBeNull()->and($item->decisions)->toContain('approve');

    $changes->approve($change->refresh(), $this->second);
    $changes->schedule($change->refresh(), $this->second);
    expect($change->refresh()->status)->toBe('scheduled')->and(($this->inForce)($this->employee))->toBe(480000.0);
});

it('is chosen in Setup → Payroll', function () {
    $admin = tenantUser($this->tenant, ['*']);
    $catalogue = app(SetupCatalogue::class);
    $setting = collect($catalogue->settingsFor('payroll'))->firstWhere('key', CompensationDuties::SETTING);
    expect($setting)->toMatchArray(['label' => 'People needed to change pay', 'value' => 4]);

    expect($catalogue->save('payroll', [$setting['field'] => '2'], 'Small team', $admin))->toContain(CompensationDuties::SETTING)
        ->and(app(SettingsRepository::class)->get(CompensationDuties::SETTING))->toBe(2)
        ->and(CompensationDuties::people())->toBe(2)
        ->and(fn () => $catalogue->save('payroll', [$setting['field'] => '3'], 'Typo', $admin))->toThrow(RuntimeException::class, 'Choose a value');
});
