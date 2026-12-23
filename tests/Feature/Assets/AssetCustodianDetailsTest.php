<?php

use App\Domain\Assets\Models\AssetCategory;
use App\Domain\Assets\Services\Assets;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Exit\Services\Exits;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\Location;
use App\Filament\Pages\AssetDesk;
use App\Filament\Resources\Assets\Pages\ListAssets;
use Livewire\Livewire;

/*
| RMS owner's request (2026-12-23): beside each asset in use, the people who run assets read who holds it (employee ID,
| department, designation, reporting manager, official email) and when that person leaves, so that the asset is
| collected from the right person and in time. "Held by people leaving" lists the assets still with someone whose exit
| is under way or done.
*/

beforeEach(function () {
    $this->travelTo('2026-12-14 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));

    $company = Company::factory()->create();
    $location = Location::factory()->create(['company_id' => $company->id]);
    $department = Department::factory()->create(['company_id' => $company->id, 'name' => 'Operations']);
    $designation = Designation::factory()->create(['name' => 'Field Engineer']);
    $hire = fn (string $name, string $code, ?int $managerId = null) => app(HireEmployeeAction::class)->handle(
        ['first_name' => $name, 'last_name' => 'Test'],
        ['joining_date' => '2025-01-01', 'employee_code' => $code, 'work_email' => strtolower($name).'@acme.test'],
        ['company_id' => $company->id, 'location_id' => $location->id, 'department_id' => $department->id, 'designation_id' => $designation->id],
        $managerId,
    );
    $this->manager = $hire('Neha', 'EMP-0001');
    $this->asha = $hire('Asha', 'EMP-0042', $this->manager->id);
    $this->ravi = $hire('Ravi', 'EMP-0043', $this->manager->id);

    $assets = app(Assets::class);
    $laptop = (int) AssetCategory::query()->where('code', 'LAPTOP')->value('id');
    $receive = fn (string $tag) => $assets->receive(['asset_category_id' => $laptop, 'asset_tag' => $tag, 'name' => "Laptop {$tag}", 'serial_number' => "SN-{$tag}"]);
    $this->ashaLaptop = $receive('L-1');
    $this->raviLaptop = $receive('L-2');
    $this->stock = $receive('L-3');
    $assets->assign($this->ashaLaptop, $this->asha, '2026-06-01');
    $assets->assign($this->raviLaptop, $this->ravi, '2026-06-01');
});

it('shows who holds each asset: employee ID, department, designation, manager and official email', function () {
    $this->actingAs(tenantUser($this->tenant, ['asset.view']));

    Livewire::withQueryParams(['view' => 'assigned'])->test(ListAssets::class)
        ->assertCanSeeTableRecords([$this->ashaLaptop, $this->raviLaptop])
        ->assertTableColumnStateSet('custodian.employee_code', 'EMP-0042', $this->ashaLaptop)
        ->assertTableColumnStateSet('custodian_department', 'Operations', $this->ashaLaptop)
        ->assertTableColumnStateSet('custodian_designation', 'Field Engineer', $this->ashaLaptop)
        ->assertTableColumnStateSet('custodian_manager', 'Neha Test', $this->ashaLaptop)
        ->assertTableColumnStateSet('custodian.work_email', 'asha@acme.test', $this->ashaLaptop)
        ->assertTableColumnStateSet('custodian_exit', null, $this->ashaLaptop);
});

it('lists the assets still with people who are leaving, with their last working day', function () {
    app(Exits::class)->initiate($this->asha, 'resignation', 'Moving to another city', '2026-12-14', '2026-12-31');

    Livewire::withQueryParams(['view' => 'leaving'])->test(ListAssets::class)
        ->assertCanSeeTableRecords([$this->ashaLaptop])
        ->assertCanNotSeeTableRecords([$this->raviLaptop, $this->stock])
        ->assertTableColumnFormattedStateSet('custodian_exit', '31 Dec 2026', $this->ashaLaptop);

    $employeeAssets = collect(collect((new AssetDesk)->deskSections())->firstWhere('label', 'Employee assets')['items']);
    expect($employeeAssets->firstWhere('label', 'Held by people leaving')['count'])->toBe(1);
});

it('shows an employee who sees only their own assets nothing about the custodian', function () {
    $own = tenantUser($this->tenant, ['asset.own']);
    $this->asha->update(['user_id' => $own->id]);
    $this->actingAs($own);

    Livewire::test(ListAssets::class)
        ->assertCanSeeTableRecords([$this->ashaLaptop])
        ->assertTableColumnHidden('custodian.employee_code')
        ->assertTableColumnHidden('custodian_manager')
        ->assertTableColumnHidden('custodian.work_email')
        ->assertTableColumnHidden('custodian_exit');
});
