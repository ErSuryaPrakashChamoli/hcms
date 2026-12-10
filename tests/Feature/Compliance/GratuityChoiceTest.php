<?php

use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Organisation\Models\Company;
use App\Filament\Resources\EstablishmentStatutoryProfiles\Pages\ManageEstablishmentStatutoryProfiles;
use App\Filament\Resources\StatutoryProfiles\StatutoryProfileResource;
use Livewire\Livewire;

// Owner, 2026-12-10: gratuity in or over CTC is chosen on Compliance → Statutory profiles, per company.
beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $this->first = Company::query()->first() ?? Company::factory()->create();
    $this->second = Company::factory()->create();
});

it('saves each company\'s choice and creates a profile only for part of CTC', function () {
    Livewire::test(ManageEstablishmentStatutoryProfiles::class)
        ->assertActionVisible('gratuity')
        ->mountAction('gratuity')
        ->assertActionDataSet(['companies' => [$this->first->id => 0, $this->second->id => 0]])
        ->setActionData(['companies' => [$this->first->id => 1, $this->second->id => 0]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(CompanyStatutoryProfile::query()->where('company_id', $this->first->id)->sole()->gratuity_in_ctc)->toBeTrue()
        ->and(CompanyStatutoryProfile::query()->where('company_id', $this->second->id)->exists())->toBeFalse()
        ->and(CompanyStatutoryProfile::query()->where('company_id', $this->first->id)->sole()->only(['pf_applicable', 'esi_applicable', 'pt_applicable', 'jurisdiction']))
        ->toBe(['pf_applicable' => true, 'esi_applicable' => true, 'pt_applicable' => true, 'jurisdiction' => 'IN'])
        ->and(StatutoryProfileResource::shouldRegisterNavigation())->toBeFalse();

    Livewire::test(ManageEstablishmentStatutoryProfiles::class)
        ->mountAction('gratuity')
        ->assertActionDataSet(['companies' => [$this->first->id => 1, $this->second->id => 0]])
        ->setActionData(['companies' => [$this->first->id => 0, $this->second->id => 0]])
        ->callMountedAction();

    expect(CompanyStatutoryProfile::query()->where('company_id', $this->first->id)->sole()->gratuity_in_ctc)->toBeFalse();
});

it('keeps the older page listed while a company profile holds other settings', function () {
    CompanyStatutoryProfile::query()->create(CompanyStatutoryProfile::defaults() + ['company_id' => $this->first->id, 'pt_state' => 'KA']);

    expect(StatutoryProfileResource::shouldRegisterNavigation())->toBeTrue();
});

it('shows the gratuity choice only to people who manage payroll settings', function () {
    $this->actingAs(tenantUser($this->tenant, ['compliance.registrations.view', 'compliance.registrations.manage']));

    Livewire::test(ManageEstablishmentStatutoryProfiles::class)->assertActionHidden('gratuity');
});
