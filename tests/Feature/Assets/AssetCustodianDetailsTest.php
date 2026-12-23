<?php

use App\Domain\Assets\Models\AssetCategory;
use App\Domain\Assets\Services\Assets;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Exit\Services\Exits;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\Location;
use App\Domain\People\Services\EmployeePhoto;
use App\Filament\Pages\AssetDesk;
use App\Filament\Resources\Assets\Pages\ListAssets;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| RMS owner's request (2026-12-23): beside each asset in use, the people who run assets read who holds it (employee ID,
| department, designation, reporting manager, official email) and when that person leaves, so that the asset is
| collected from the right person and in time. "Held by people leaving" lists the assets still with someone whose exit
| is under way or done. Beside the name, the photo of the person holding the asset (their passport-size photograph), for
| the people who run assets only when that person holds or held an asset.
*/

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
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

    $this->photograph = DocumentType::query()->where('code', 'PHOTOGRAPH')->firstOrFail();
    $this->assetDesk = tenantUser($this->tenant, ['asset.view']);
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

it('shows the people who run assets the photo of whoever holds an asset: their passport-size photograph', function () {
    app(Documents::class)->store($this->asha, UploadedFile::fake()->image('asha.jpg', 40, 40), $this->photograph);
    $this->actingAs($this->assetDesk);
    $url = app(EmployeePhoto::class)->url($this->asha);

    Livewire::withQueryParams(['view' => 'assigned'])->test(ListAssets::class)
        ->assertTableColumnStateSet('custodian_photo', $url, $this->ashaLaptop)
        ->assertTableColumnStateSet('custodian_photo', null, $this->raviLaptop);

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('refuses the photo to anyone who neither runs assets nor may open it, for someone who never held an asset, and without a signed link', function () {
    app(Documents::class)->store($this->asha, UploadedFile::fake()->image('asha.jpg', 40, 40), $this->photograph);
    app(Documents::class)->store($this->manager, UploadedFile::fake()->image('neha.jpg', 40, 40), $this->photograph);
    $photos = app(EmployeePhoto::class);
    $ashaUrl = $photos->url($this->asha, $this->assetDesk);
    $nehaUrl = $photos->url($this->manager, $this->assetDesk);

    $this->actingAs(tenantUser($this->tenant, ['employee.view']))->get($ashaUrl)->assertForbidden();
    $this->actingAs($this->assetDesk)->get($nehaUrl)->assertForbidden();
    $this->get(route('employees.photo', ['employee' => $this->asha->id, 'v' => 'd1']))->assertForbidden();
    $this->get($ashaUrl)->assertOk();
});

it('never shows a photograph that is not a picture, or one of a restricted type the reader may not see', function () {
    $documents = app(Documents::class);
    $photos = app(EmployeePhoto::class);
    $this->actingAs($this->assetDesk);

    $documents->store($this->asha, UploadedFile::fake()->create('asha.pdf', 20, 'application/pdf'), $this->photograph);
    expect($photos->url($this->asha->fresh()))->toBeNull();

    // Named a picture, but the bytes are not one: the link exists, the file is never served.
    $documents->store($this->asha, UploadedFile::fake()->createWithContent('asha.jpg', 'not a picture'), $this->photograph);
    $this->get($photos->url($this->asha->fresh()))->assertNotFound();

    $documents->store($this->asha, UploadedFile::fake()->image('asha.jpg', 40, 40), $this->photograph);
    $healthRole = tenantUser($this->tenant, ['document.view'])->roles()->firstOrFail();
    $this->photograph->update(['access_restricted' => true, 'access_role_ids' => [$healthRole->id]]);
    expect($photos->url($this->asha->fresh()))->toBeNull();
});
