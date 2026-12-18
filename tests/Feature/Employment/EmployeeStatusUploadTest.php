<?php

use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\FeatureFlags;
use Illuminate\Support\Facades\Storage;

/* Owner, 2026-12-18: employees uploaded as Full time all showed Probation. The upload takes the status and the confirmation date. */

beforeEach(function () {
    $this->travelTo('2026-12-18 09:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    app(FeatureFlags::class)->setForTenant($this->tenant, EmployeeImports::FEATURE, true, platformAdmin(), 'Data migration agreed');
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->company = Company::factory()->create(['code' => 'ALPHA']);
});

function statusUpload(string $csv, string $mode = 'both'): EmployeeImport
{
    $service = app(EmployeeImports::class);
    $path = EmployeeImports::directory().'/'.uniqid().'.csv';
    Storage::disk('local')->put($path, $csv);
    $import = $service->inspect($service->register($path, 'people.csv', auth()->user()));

    return $service->validate($service->map($import, $import->mapping, ['mode' => $mode]));
}

function statusRun(EmployeeImport $import): EmployeeImport
{
    $service = app(EmployeeImports::class);

    return $service->run($service->approve($import, auth()->user(), 'Migration'), auth()->user());
}

it('loads people as confirmed, active or on probation, as the file says', function () {
    $import = statusUpload("First name,Last name,Employee code,Joining date,Company,Employee status,Confirmation date\n"
        ."Asha,Rao,E1,2022-04-01,ALPHA,Confirmed,2022-10-01\n"
        ."Ravi,Kumar,E2,2023-01-10,ALPHA,,2023-07-10\n"
        ."Meena,Iyer,E3,2024-02-01,ALPHA,Active,\n"
        ."Kabir,Das,E4,2026-11-01,ALPHA,,\n"
        ."Nina,Roy,E5,2024-02-01,ALPHA,Confirmed,\n"
        ."Omar,Ali,E6,2024-02-01,ALPHA,Permanent,\n"
        ."Pia,Sen,E7,2024-02-01,ALPHA,Confirmed,2024-01-01\n");

    $errors = $import->rows()->orderBy('row_number')->pluck('errors', 'row_number');
    expect($import->create_count)->toBe(4)->and($import->error_count)->toBe(3)
        ->and($errors[5])->toBe(['Confirmation date is required for a confirmed employee.'])
        ->and($errors[6])->toBe(['Employee status must be Probation, Confirmed or Active (no probation).'])
        ->and($errors[7])->toBe(['Confirmation date cannot be before the joining date.']);

    statusRun($import);
    $state = fn (string $code) => Employee::query()->where('employee_code', $code)->first();
    expect($state('E1')->lifecycle_state)->toBe(LifecycleState::Confirmed)->and($state('E1')->confirmation_date->toDateString())->toBe('2022-10-01')
        ->and($state('E2')->lifecycle_state)->toBe(LifecycleState::Confirmed)
        ->and($state('E3')->lifecycle_state)->toBe(LifecycleState::Active)->and($state('E3')->probation_end_date)->toBeNull()
        ->and($state('E4')->lifecycle_state)->toBe(LifecycleState::Probation);
});

it('confirms people already on file who are still on probation, and leaves the others as they are', function () {
    $hire = fn (string $code) => app(HireEmployeeAction::class)->handle(['first_name' => 'P', 'last_name' => $code], ['joining_date' => '2023-01-01', 'employee_code' => $code], ['company_id' => $this->company->id]);
    $onProbation = $hire('P1');
    $confirmed = app(HireEmployeeAction::class)->handle(['first_name' => 'Q', 'last_name' => 'Two'], ['joining_date' => '2023-01-01', 'employee_code' => 'P2'], ['company_id' => $this->company->id], null, null, LifecycleState::Confirmed, '2023-06-01');
    expect($onProbation->lifecycle_state)->toBe(LifecycleState::Probation);

    $import = statusUpload("Employee code,Employee status,Confirmation date\nP1,Confirmed,2023-07-01\nP2,Confirmed,2024-01-01\n", 'update');
    expect($import->update_count)->toBe(2)->and($import->error_count)->toBe(0);
    statusRun($import);

    expect($onProbation->refresh()->lifecycle_state)->toBe(LifecycleState::Confirmed)
        ->and($onProbation->confirmation_date->toDateString())->toBe('2023-07-01')
        ->and($onProbation->probation_end_date->toDateString())->toBe('2023-07-01')
        ->and($confirmed->refresh()->confirmation_date->toDateString())->toBe('2023-06-01');
});

it('exports the status and confirmation date, and the file reads back without changing anyone', function () {
    app(FeatureFlags::class)->setForTenant($this->tenant, EmployeeImports::EXPORT_FEATURE, true, platformAdmin(), 'Export agreed');
    $hire = fn (string $code, ?LifecycleState $state = null, ?string $confirmed = null) => app(HireEmployeeAction::class)
        ->handle(['first_name' => 'P', 'last_name' => $code], ['joining_date' => '2023-01-01', 'employee_code' => $code], ['company_id' => $this->company->id], null, null, $state, $confirmed);
    $people = ['X1' => $hire('X1'), 'X2' => $hire('X2', LifecycleState::Confirmed, '2023-06-01'), 'X3' => $hire('X3', LifecycleState::Active)];
    // Confirmed first and Active since: the confirmation date stays on the record, and is not written beside Active.
    $people['X4'] = $hire('X4', LifecycleState::Confirmed, '2023-06-01');
    app(LifecycleEngine::class)->transition($people['X4'], LifecycleState::Active, now(), 'Moved on');
    $states = fn () => collect($people)->map(fn (Employee $e) => [$e->refresh()->lifecycle_state->value, $e->confirmation_date?->toDateString()])->all();
    $before = $states();

    $csv = app(EmployeeImports::class)->export(Employee::query(), $this->hr);
    $rows = array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim($csv)));
    $at = array_flip($rows[0]);
    $written = collect(array_slice($rows, 1))->mapWithKeys(fn (array $r) => [$r[$at['Employee code']] => [$r[$at['Employee status']], $r[$at['Confirmation date']]]])->all();
    expect($written)->toBe(['X1' => ['Probation', ''], 'X2' => ['Confirmed', '2023-06-01'], 'X3' => ['Active', ''], 'X4' => ['Active', '']]);

    $import = statusUpload($csv, 'update');
    expect($import->error_count)->toBe(0)->and($import->update_count)->toBe(4);
    statusRun($import);
    expect($states())->toBe($before);
});
