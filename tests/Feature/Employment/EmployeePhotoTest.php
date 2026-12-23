<?php

use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\Location;
use App\Domain\People\Services\EmployeePhoto;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| RMS owner's request (2026-12-23): an employee's photo is their newest passport-size photograph, the one the recruitment
| system handed over included. HR changes it on the Employee 360 (a new version that replaces the earlier ones), and the
| photo shows there beside the name, to whoever may open the photograph.
*/

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));

    $company = Company::factory()->create();
    $this->asha = app(HireEmployeeAction::class)->handle(
        ['first_name' => 'Asha', 'last_name' => 'Rao'],
        ['joining_date' => '2025-01-01', 'employee_code' => 'EMP-0042'],
        ['company_id' => $company->id, 'location_id' => Location::factory()->create(['company_id' => $company->id])->id,
            'department_id' => Department::factory()->create(['company_id' => $company->id])->id, 'designation_id' => Designation::factory()->create()->id],
    );
    $this->photograph = DocumentType::query()->where('code', 'PHOTOGRAPH')->firstOrFail();
    $this->fromRms = app(Documents::class)->store($this->asha, UploadedFile::fake()->image('photo.jpg', 40, 40), $this->photograph, origin: ['source' => 'rms']);
});

it('lets HR change the photo: the new one replaces the one from the recruitment system and shows on the Employee 360', function () {
    $this->actingAs(tenantUser($this->tenant, ['employee.view', 'document.view', 'document.upload']));

    Livewire::test(ViewEmployee::class, ['record' => $this->asha->id])
        ->callAction('changePhoto', ['photo' => UploadedFile::fake()->image('asha-new.png', 40, 40), 'audit_reason' => 'Clearer picture'])
        ->assertHasNoActionErrors();

    $photo = $this->asha->fresh()->photograph;
    expect($photo->original_name)->toBe('asha-new.png')
        ->and($photo->version)->toBe(2)
        ->and($this->fromRms->fresh()->status)->toBe('archived');
    Livewire::test(ViewEmployee::class, ['record' => $this->asha->id])->assertSeeHtml("/employees/{$this->asha->id}/photo?");
    $this->get(app(EmployeePhoto::class)->url($this->asha->fresh()))->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('takes only a JPEG or PNG picture', function () {
    $this->actingAs(tenantUser($this->tenant, ['employee.view', 'document.view', 'document.upload']));

    Livewire::test(ViewEmployee::class, ['record' => $this->asha->id])
        ->callAction('changePhoto', ['photo' => UploadedFile::fake()->createWithContent('asha.pdf', '%PDF-1.4 not a face')])
        ->assertHasActionErrors(['photo']);
    expect(fn () => app(EmployeePhoto::class)->change($this->asha, UploadedFile::fake()->createWithContent('asha.jpg', 'not a picture')))
        ->toThrow(RuntimeException::class, 'Choose a JPEG or PNG picture.');

    expect(EmployeeDocument::query()->where('employee_id', $this->asha->id)->count())->toBe(1);
});

it('shows the photo to whoever may open the photograph, and lets only those who may upload documents change it', function () {
    $this->actingAs(tenantUser($this->tenant, ['employee.view', 'document.view']));
    Livewire::test(ViewEmployee::class, ['record' => $this->asha->id])
        ->assertActionHidden('changePhoto')
        ->assertSeeHtml("/employees/{$this->asha->id}/photo?");

    $this->actingAs(tenantUser($this->tenant, ['employee.view']));
    Livewire::test(ViewEmployee::class, ['record' => $this->asha->id])->assertDontSeeHtml("/employees/{$this->asha->id}/photo?");
    $this->get(app(EmployeePhoto::class)->url($this->asha, tenantUser($this->tenant, ['employee.view', 'document.view'])))->assertForbidden();
});
