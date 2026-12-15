<?php

use App\Domain\Analytics\Services\ReportRunner;
use App\Domain\Assets\Models\Asset;
use App\Domain\Assets\Models\AssetCategory;
use App\Domain\Assets\Models\AssetRequest;
use App\Domain\Assets\Models\AssetSubtype;
use App\Domain\Assets\Services\AssetRequests;
use App\Domain\Assets\Services\Assets;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopeGroups;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Location;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Employees\RelationManagers\AssetsRelationManager;
use Livewire\Livewire;

/*
| Closure D52 (revised): the asset register follows the reader's organisation scope on every surface (register list,
| details, global search, reports, request fulfilment). A limited reader reaches an asset held by someone they reach, or
| one whose owner company / location fit their company / location limits; a department (or other) limit reaches assets
| only through their custodian. Readers with no limit — granted the asset right without a scope — stay organisation-wide.
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);

    $this->alpha = Company::factory()->create(['name' => 'Alpha Ltd']);
    $this->beta = Company::factory()->create(['name' => 'Beta Ltd']);
    $this->pune = Location::factory()->create(['company_id' => $this->alpha->id, 'name' => 'Pune office']);
    $this->delhi = Location::factory()->create(['company_id' => $this->beta->id, 'name' => 'Delhi office']);
    $this->ops = Department::factory()->create(['company_id' => $this->alpha->id, 'name' => 'Operations']);
    $this->sales = Department::factory()->create(['company_id' => $this->beta->id, 'name' => 'Sales']);

    $hire = fn (string $name, Company $company, Location $location, Department $department) => app(HireEmployeeAction::class)->handle(
        ['first_name' => $name, 'last_name' => 'Test'], ['joining_date' => '2025-01-01'],
        ['company_id' => $company->id, 'location_id' => $location->id, 'department_id' => $department->id]);
    $this->asha = $hire('Asha', $this->alpha, $this->pune, $this->ops);      // Alpha, Pune, Operations
    $this->ben = $hire('Ben', $this->beta, $this->delhi, $this->sales);      // Beta, Delhi, Sales

    $assets = app(Assets::class);
    $laptop = (int) AssetCategory::query()->where('code', 'LAPTOP')->value('id');
    $receive = fn (string $tag, Company $company, Location $location) => $assets->receive(['asset_category_id' => $laptop, 'asset_tag' => $tag,
        'name' => "Laptop {$tag}", 'serial_number' => "SN-{$tag}", 'company_id' => $company->id, 'location_id' => $location->id, 'purchase_cost' => 50000]);
    // A1: Alpha stock. A2: Alpha's, held by Ben (Beta). B1: Beta stock. B2: Beta's, held by Asha (Alpha).
    $this->a1 = $receive('A1', $this->alpha, $this->pune);
    $this->a2 = $receive('A2', $this->alpha, $this->pune);
    $this->b1 = $receive('B1', $this->beta, $this->delhi);
    $this->b2 = $receive('B2', $this->beta, $this->delhi);
    $assets->assign($this->a2, $this->ben, '2026-09-15');
    $assets->assign($this->b2, $this->asha, '2026-09-15');
});

/** A user with the given asset rights, limited by $scope (dimension => ids; [] = organisation-wide). */
function assetReader(array $scope, array $permissions = ['asset.view', 'analytics.reports']): User
{
    $user = tenantUser(test()->tenant, $permissions);
    if ($scope !== []) {
        app(AccessScopes::class)->assign($user, $scope);
    }

    return $user;
}

/** @return list<string> the asset tags the register lists to the signed-in user */
function registerTags(): array
{
    return Livewire::test(ListAssets::class)->instance()->getFilteredTableQuery()->reorder('asset_tag')->pluck('asset_tag')->all();
}

/** @return list<string> the asset tags the assets report lists to the signed-in user */
function reportTags(): array
{
    return collect(app(ReportRunner::class)->execute('assets', ['fields' => ['asset_tag']], auth()->user())->rows)->pluck('asset_tag')->sort()->values()->all();
}

it('keeps the organisation-wide register to readers with the asset right and no scope', function () {
    $this->actingAs(assetReader([]));
    expect(registerTags())->toBe(['A1', 'A2', 'B1', 'B2'])->and(reportTags())->toBe(['A1', 'A2', 'B1', 'B2']);

    // An employee with only "my assets" sees what is in their own custody, nothing else.
    $asha = tenantUser($this->tenant, ['asset.own']);
    $this->asha->update(['user_id' => $asha->id]);
    $this->actingAs($asha);
    expect(registerTags())->toBe(['B2']);
    Livewire::test(ViewAsset::class, ['record' => $this->a1->id])->assertNotFound();
});

it('limits a company or location reader to their own assets and the assets their people hold', function () {
    // Alpha: its own A1 and A2 (A2 is held by Ben of Beta) and B2, which Asha of Alpha holds.
    $this->actingAs(assetReader(['company' => [$this->alpha->id]]));
    expect(registerTags())->toBe(['A1', 'A2', 'B2'])->and(reportTags())->toBe(['A1', 'A2', 'B2']);

    $this->actingAs(assetReader(['location' => [$this->delhi->id]]));
    expect(registerTags())->toBe(['A2', 'B1', 'B2'])->and(reportTags())->toBe(['A2', 'B1', 'B2']);

    $this->actingAs(assetReader(['company' => [$this->beta->id], 'location' => [$this->delhi->id]]));
    expect(registerTags())->toBe(['A2', 'B1', 'B2']);
});

it('limits a department reader to the assets their department holds, never stock', function () {
    $this->actingAs(assetReader(['department' => [$this->ops->id]]));
    expect(registerTags())->toBe(['B2'])->and(reportTags())->toBe(['B2']);

    $this->actingAs(assetReader(['department' => [Department::factory()->create(['company_id' => $this->alpha->id])->id]]));
    expect(registerTags())->toBe([])->and(reportTags())->toBe([]);
});

it('refuses the details, edits and global search of an asset outside the scope', function () {
    $reader = assetReader(['company' => [$this->alpha->id]], ['asset.view', 'asset.manage', 'asset.assign']);
    $this->actingAs($reader);

    Livewire::test(ViewAsset::class, ['record' => $this->a1->id])->assertOk();
    Livewire::test(ViewAsset::class, ['record' => $this->b1->id])->assertNotFound();
    $b1 = Asset::query()->withoutGlobalScopes([AccessScope::class])->find($this->b1->id);
    expect($reader->can('view', $b1))->toBeFalse()->and($reader->can('update', $b1))->toBeFalse()->and($reader->can('assign', $b1))->toBeFalse()
        ->and($reader->can('view', $this->a1->refresh()))->toBeTrue();

    $titles = collect(AssetResource::getGlobalSearchResults('Laptop'))->pluck('title')->map(fn ($t) => (string) $t)->sort()->values()->all();
    expect($titles)->toBe(['A1', 'A2', 'B2']);
});

it('names a custodian outside the scope as outside your access, not as stock', function () {
    // Delhi's reader sees Alpha's A2 because Ben of Delhi holds it, and B2 because Beta owns it in Delhi, held by Asha.
    $this->actingAs(assetReader(['location' => [$this->delhi->id]]));
    Livewire::test(ViewAsset::class, ['record' => $this->b2->id])->assertSee('Outside your access')->assertDontSee('Asha');
    Livewire::test(ViewAsset::class, ['record' => $this->a2->id])->assertSee('Ben');
});

it('reaches stock through an organisation data-access group on company, and only custody through other groups', function () {
    $companyGroup = assetReader([]);
    app(AccessScopeGroups::class)->save(null, ['name' => 'Beta assets', 'module' => 'asset', 'rules' => ['company' => [$this->beta->id]], 'members' => [$companyGroup->id]], $this->admin, 'Test');
    $this->actingAs($companyGroup);
    expect(registerTags())->toBe(['A2', 'B1', 'B2']);

    $departmentGroup = assetReader([]);
    app(AccessScopeGroups::class)->save(null, ['name' => 'Ops assets', 'module' => 'asset', 'rules' => ['department' => [$this->ops->id]], 'members' => [$departmentGroup->id]], $this->admin, 'Test');
    $this->actingAs($departmentGroup);
    expect(registerTags())->toBe(['B2']);
});

it('refuses to hand over an asset outside the scope of the person fulfilling a request', function () {
    $requests = app(AssetRequests::class);
    $laptop = (int) AssetCategory::query()->where('code', 'LAPTOP')->value('id');
    $request = AssetRequest::query()->create(['employee_id' => $this->asha->id, 'kind' => 'new', 'asset_category_id' => $laptop, 'status' => 'approved', 'number' => 'AR-T1', 'reason' => 'New joiner']);

    $alphaDesk = assetReader(['company' => [$this->alpha->id]], ['asset.view', 'asset.assign', 'asset.manage']);
    $b1 = Asset::query()->withoutGlobalScopes([AccessScope::class])->find($this->b1->id);
    expect(fn () => $requests->fulfil($request, $b1, [], $alphaDesk))->toThrow(RuntimeException::class, 'outside your access');
    expect($b1->refresh()->status)->toBe('in_stock');

    $requests->fulfil($request, $this->a1, [], $alphaDesk);
    expect($this->a1->refresh()->custodian_id)->toBe($this->asha->id);
});

it('keeps the employee 360 custody history whole when an asset moved outside the reader\'s scope', function () {
    // Asha (Alpha) returns B2; Beta's B2 then goes to Ben in Delhi, outside an Alpha reader's reach.
    app(Assets::class)->returnAsset($this->b2->refresh());
    app(Assets::class)->assign($this->b2->refresh(), $this->ben, '2026-09-20');

    $this->actingAs(assetReader(['company' => [$this->alpha->id]], ['asset.view', 'employee.view']));
    expect(registerTags())->toBe(['A1', 'A2']);
    Livewire::test(AssetsRelationManager::class, ['ownerRecord' => Employee::query()->find($this->asha->id), 'pageClass' => ViewEmployee::class])
        ->assertOk()->assertSee('B2')->assertSee('Laptop B2');
});

it('still finds a duplicate serial number outside the scope of the person adding an asset', function () {
    $subtype = AssetSubtype::query()->create(['asset_category_id' => (int) $this->b1->asset_category_id, 'name' => 'Ultrabook', 'code' => 'UB', 'allow_duplicate_serial' => false, 'status' => 'active']);
    Asset::query()->whereKey($this->b1->id)->update(['asset_subtype_id' => $subtype->id]);

    $this->actingAs(assetReader(['company' => [$this->alpha->id]], ['asset.view', 'asset.manage']));
    expect(fn () => app(Assets::class)->receive(['asset_category_id' => (int) $this->b1->asset_category_id, 'asset_subtype_id' => $subtype->id, 'asset_tag' => 'A9',
        'name' => 'Laptop A9', 'serial_number' => 'SN-B1', 'company_id' => $this->alpha->id]))->toThrow(RuntimeException::class, 'already used');
});

it('asks a manager limited to some companies for the owner company, so a new asset stays in their reach', function () {
    $this->actingAs(assetReader(['company' => [$this->alpha->id]], ['asset.view', 'asset.manage']));
    $laptop = (int) AssetCategory::query()->where('code', 'LAPTOP')->value('id');
    $form = ['asset_category_id' => $laptop, 'asset_tag' => 'A7', 'name' => 'Laptop A7', 'serial_number' => 'SN-A7', 'condition' => 'new'];

    Livewire::test(CreateAsset::class)->fillForm($form)->call('create')->assertHasFormErrors(['company_id' => 'required']);
    Livewire::test(CreateAsset::class)->fillForm($form + ['company_id' => $this->alpha->id])->call('create')->assertHasNoFormErrors();
    expect(registerTags())->toContain('A7');
});
