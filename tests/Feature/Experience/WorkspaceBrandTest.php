<?php

use App\Domain\Configuration\Services\SettingFiles;
use App\Domain\Configuration\Services\SetupCatalogue;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\Home;
use App\Filament\Pages\SetupCentre;
use App\Filament\Support\WorkspaceIdentity;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/* Workspace brand (Setup → Core HR → Workspace brand): the organisation's or a company's name and logo at the top of the menu. */

beforeEach(function () {
    Storage::fake(config('humiq.documents.disk'));
    $this->tenant = provisionTenant('Demo Group');
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->settings = app(SettingsRepository::class);
});

function brandPng(): string
{
    // Kept in a variable: the fake file's temporary copy is removed once the object is gone.
    $image = UploadedFile::fake()->image('logo.png', 40, 40);

    return (string) file_get_contents($image->getRealPath());
}

/** A company with its own logo in the organisation's logo folder. */
function brandCompany(string $name, string $code, bool $logo = true, array $attributes = []): Company
{
    $company = Company::factory()->create(['name' => $name, 'code' => $code] + $attributes);
    if ($logo) {
        $path = Company::logoDirectory()."/{$code}.png";
        Storage::disk(config('humiq.documents.disk'))->put($path, brandPng());
        $company->update(['logo_path' => $path]);
    }

    return $company;
}

function brandNow(): array
{
    WorkspaceIdentity::forget();

    return WorkspaceIdentity::current();
}

it('shows the only company automatically, and the organisation once there are several', function () {
    $india = brandCompany('Demo India', 'DIN', attributes: ['legal_name' => 'Demo India Private Limited']);

    $brand = brandNow();
    expect($brand['kind'])->toBe('company')
        ->and($brand['name'])->toBe('Demo India')
        ->and($brand['hint'])->toBe('Demo India Private Limited')
        ->and($brand['logo'])->toContain('/workspace/brand-logo');
    $this->get(Home::getUrl())->assertOk()->assertSee('pos-brand is-entity', false)->assertSee('Demo India')
        // HumIQ still signs the menu, under the entity's name.
        ->assertSeeInOrder(['pos-brand-entity', 'Demo India', 'pos-brand-sign', 'workspace by', 'Hum<span>IQ</span>'], false);

    brandCompany('Demo UAE', 'DAE', logo: false);
    $brand = brandNow();
    expect($brand['kind'])->toBe('organisation')
        ->and($brand['name'])->toBe('Demo Group')
        ->and($brand['logo'])->toBeNull()
        ->and($brand['initials'])->toBe('DG')
        ->and($brand['hint'])->toBe('Demo Group · 2 companies: Demo India, Demo UAE');

    // An inactive company does not count: one active company again.
    Company::query()->where('code', 'DAE')->update(['status' => ActiveStatus::Inactive->value]);
    expect(brandNow()['name'])->toBe('Demo India');
});

it('shows one chosen company, the organisation, or HumIQ for everyone', function () {
    brandCompany('Demo India', 'DIN');
    $uae = brandCompany('Demo UAE', 'DAE', logo: false);
    $this->settings->set('branding.display_name', 'Demo Holdings', 'Name');

    $this->settings->set('branding.workspace_identity', 'company', 'One company');
    $this->settings->set('branding.workspace_company_id', $uae->id, 'One company');
    expect(brandNow())->toMatchArray(['kind' => 'company', 'name' => 'Demo UAE', 'logo' => null, 'initials' => 'DU']);

    // The organisation's logo stands in for a company without one.
    $orgLogo = app(SettingFiles::class)->directory().'/logo.png';
    Storage::disk(SettingFiles::disk())->put($orgLogo, brandPng());
    $this->settings->set('branding.logo_path', $orgLogo, 'Logo');
    expect(brandNow()['logo'])->not->toBeNull();

    // A chosen company that was closed: the automatic choice (here the organisation).
    $uae->update(['status' => ActiveStatus::Inactive]);
    brandCompany('Demo UK', 'DUK');
    expect(brandNow())->toMatchArray(['kind' => 'organisation', 'name' => 'Demo Holdings']);

    $this->settings->set('branding.workspace_identity', 'organisation', 'Group');
    expect(brandNow())->toMatchArray(['kind' => 'organisation', 'name' => 'Demo Holdings']);

    $this->settings->set('branding.workspace_identity', 'humiq', 'Product');
    $brand = brandNow();
    expect($brand['kind'])->toBe('humiq')->and($brand['logo'])->not->toBeNull();
    $this->get(Home::getUrl())->assertOk()->assertDontSee('pos-brand is-entity', false)->assertSee('Hum<span>IQ</span>', false);
});

it('shows each employee their own company, and the organisation to people outside one company', function () {
    $india = brandCompany('Demo India', 'DIN');
    $uae = brandCompany('Demo UAE', 'DAE');
    $this->settings->set('branding.workspace_identity', 'own_company', 'Multi-entity');

    $employee = employeeWithUser(userPermissions: ['employee.self']);
    EmployeePosition::query()->where('employee_id', $employee->id)->update(['company_id' => $uae->id]);

    $this->actingAs($employee->user);
    expect(brandNow())->toMatchArray(['kind' => 'company', 'name' => 'Demo UAE']);

    // The logo link names nobody's company: it serves the logo of the brand the person is shown.
    $response = $this->get(route('workspace.brand-logo'))->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($response->headers->get('Cache-Control'))->toContain('private');

    $this->actingAs($this->admin);
    expect(brandNow())->toMatchArray(['kind' => 'organisation', 'name' => 'Demo Group']);
    // Without an organisation logo there is nothing to fetch.
    $this->get(route('workspace.brand-logo'))->assertNotFound();
});

it('never serves a logo from outside the organisation\'s own folders, and signed-out visitors get nothing', function () {
    $company = brandCompany('Demo India', 'DIN', logo: false);
    Storage::disk(config('humiq.documents.disk'))->put('tenants/999/organisation/logos/x.png', brandPng());
    $company->update(['logo_path' => 'tenants/999/organisation/logos/x.png']);

    expect(brandNow()['logo'])->toBeNull();
    $this->get(route('workspace.brand-logo'))->assertNotFound();

    auth()->logout();
    $this->get(route('workspace.brand-logo'))->assertRedirect();
});

it('is chosen in Setup by the organisation\'s administrator; the company picker appears only for one company', function () {
    $india = brandCompany('Demo India', 'DIN');
    brandCompany('Demo UAE', 'DAE');
    $mode = SetupCatalogue::field('branding.workspace_identity');
    $company = SetupCatalogue::field('branding.workspace_company_id');

    Livewire::test(SetupCentre::class, ['module' => 'core'])->assertOk()
        ->assertSee('Name and logo at the top of the menu')
        ->assertSee('Each person\'s own company')
        ->assertDontSee('Company to show')
        ->set("data.{$mode}", 'company')
        ->assertSee('Company to show');

    $catalogue = app(SetupCatalogue::class);
    expect($catalogue->save('core', [$mode => 'company', $company => $india->id], 'Show India', $this->admin))->toEqualCanonicalizing(['branding.workspace_identity', 'branding.workspace_company_id'])
        ->and(fn () => $catalogue->save('core', [$mode => 'everyone'], 'x', $this->admin))->toThrow(RuntimeException::class, 'Choose a value')
        ->and(fn () => $catalogue->save('core', [$mode => 'organisation'], 'x', tenantUser($this->tenant, ['settings.view'])))->toThrow(RuntimeException::class, 'cannot change settings');

    expect(brandNow()['name'])->toBe('Demo India');
});

it('makes up initials from a name without its legal form', function (string $name, string $initials) {
    expect(WorkspaceIdentity::initials($name))->toBe($initials);
})->with([
    ['Acme Technologies Pvt Ltd', 'AT'],
    ['Globex', 'GL'],
    ['The Demo Group', 'DG'],
    ['Markedge Private Limited', 'MA'],
]);
