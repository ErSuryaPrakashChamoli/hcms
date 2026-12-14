<?php

use App\Domain\Analytics\Models\Report;
use App\Domain\Analytics\Services\DatasetRegistry;
use App\Domain\Analytics\Services\ReportLibrary;
use App\Domain\Analytics\Services\ReportRunner;
use App\Domain\Assets\Models\AssetCategory;
use App\Domain\Assets\Services\Assets;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Location;
use App\Filament\Pages\ReportLibraryPage;
use App\Filament\Resources\Reports\ReportResource;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';

/*
| Go-live capability review: asset reports (AssetsDataset and its library templates). The figures for a small known
| register, the reader's organisation scope (company / location; a dimension an asset does not carry shows nothing), and
| who may run them at all (asset.view for the dataset, an analytics right for the report screens).
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->runner = app(ReportRunner::class);

    $this->alpha = Company::factory()->create(['name' => 'Alpha Ltd']);
    $this->beta = Company::factory()->create(['name' => 'Beta Ltd']);
    $this->pune = Location::factory()->create(['company_id' => $this->alpha->id, 'name' => 'Pune office']);
    $this->mumbai = Location::factory()->create(['company_id' => $this->alpha->id, 'name' => 'Mumbai office']);
    $this->delhi = Location::factory()->create(['company_id' => $this->beta->id, 'name' => 'Delhi office']);

    // Five assets: Alpha has two laptops in Pune (one assigned) and a phone in Mumbai (in repair); Beta has a laptop
    // in stock and a retired phone in Delhi.
    $assets = app(Assets::class);
    $laptop = (int) AssetCategory::query()->where('code', 'LAPTOP')->value('id');
    $mobile = (int) AssetCategory::query()->where('code', 'MOBILE')->value('id');
    $receive = fn (string $tag, int $category, Company $company, Location $location, int $cost) => $assets->receive(['asset_category_id' => $category, 'asset_tag' => $tag,
        'name' => "Asset {$tag}", 'serial_number' => "SN-{$tag}", 'company_id' => $company->id, 'location_id' => $location->id, 'purchase_cost' => $cost, 'purchase_date' => '2026-09-01']);
    $assigned = $receive('LT-A1', $laptop, $this->alpha, $this->pune, 80000);
    $receive('LT-A2', $laptop, $this->alpha, $this->pune, 70000);
    $repair = $receive('MB-A3', $mobile, $this->alpha, $this->mumbai, 30000);
    $receive('LT-B1', $laptop, $this->beta, $this->delhi, 90000);
    $retired = $receive('MB-B2', $mobile, $this->beta, $this->delhi, 20000);

    $this->holder = activeEmployee(null, ['asset.own']);
    $assets->assign($assigned, $this->holder, '2026-09-15');
    $assets->sendForRepair($repair, 'Cracked screen', 'Phone shop');
    $assets->retire($retired, 'End of life');
});

/** status => count, statuses in order. */
function assetReportByStatus(): array
{
    $result = app(ReportRunner::class)->execute('assets', ['fields' => ['status'], 'group_by' => 'status', 'aggregations' => [['fn' => 'count']], 'sort' => ['field' => 'status', 'dir' => 'asc']], auth()->user());

    return collect($result->rows)->mapWithKeys(fn (array $row) => [$row['status'] => $row['count']])->all();
}

/** category => [count, purchase cost], from the library's "Assets by category and status" template. */
function assetReportByCategory(): array
{
    $result = app(ReportRunner::class)->execute('assets', app(ReportLibrary::class)->find('assets_by_category')['definition'], auth()->user());

    return collect($result->rows)->sortBy('category')->mapWithKeys(fn (array $row) => [$row['category'] => [$row['count'], $row['sum_purchase_cost']]])->all();
}

/** @return list<string> the asset tags the signed-in reader's report lists */
function assetReportTags(): array
{
    return collect(app(ReportRunner::class)->execute('assets', ['fields' => ['asset_tag']], auth()->user())->rows)->pluck('asset_tag')->all();
}

it('counts the register by status and category and lists the assigned assets', function () {
    expect(assetReportByStatus())->toBe(['assigned' => 1, 'in_repair' => 1, 'in_stock' => 2, 'retired' => 1])
        ->and(assetReportByCategory())->toBe(['Laptop' => [3, 240000.0], 'Mobile phone' => [2, 50000.0]])
        ->and(assetReportTags())->toBe(['LT-A1', 'LT-A2', 'LT-B1', 'MB-A3', 'MB-B2']);

    $assigned = $this->runner->execute('assets', app(ReportLibrary::class)->find('assets_assigned')['definition'], $this->hr);
    expect($assigned->total)->toBe(1)
        ->and($assigned->rows[0])->toMatchArray(['asset_tag' => 'LT-A1', 'category' => 'Laptop', 'custodian' => $this->holder->person->full_name, 'location' => 'Pune office']);

    $kpi = $this->runner->execute('assets', ['fields' => ['count', 'purchase_cost'], 'visualization' => ['type' => 'kpi', 'y' => 'purchase_cost']], $this->hr);
    expect($kpi->total)->toBe(5)->and($kpi->kpi)->toBe(290000.0);
});

it('keeps a scoped reader to the assets of their company or location', function () {
    $alphaReader = tenantUser($this->tenant, ['asset.view', 'analytics.reports']);
    app(AccessScopes::class)->assign($alphaReader, ['company' => [$this->alpha->id]]);
    $this->actingAs($alphaReader);
    expect(assetReportTags())->toBe(['LT-A1', 'LT-A2', 'MB-A3'])
        ->and(assetReportByStatus())->toBe(['assigned' => 1, 'in_repair' => 1, 'in_stock' => 1])
        ->and(assetReportByCategory())->toBe(['Laptop' => [2, 150000.0], 'Mobile phone' => [1, 30000.0]]);

    $puneReader = tenantUser($this->tenant, ['asset.view', 'analytics.reports']);
    app(AccessScopes::class)->assign($puneReader, ['location' => [$this->pune->id]]);
    $this->actingAs($puneReader);
    expect(assetReportTags())->toBe(['LT-A1', 'LT-A2'])
        ->and(assetReportByCategory())->toBe(['Laptop' => [2, 150000.0]]);

    $betaReader = tenantUser($this->tenant, ['asset.view', 'analytics.reports']);
    app(AccessScopes::class)->assign($betaReader, ['company' => [$this->beta->id], 'location' => [$this->delhi->id]]);
    $this->actingAs($betaReader);
    expect(assetReportTags())->toBe(['LT-B1', 'MB-B2'])
        ->and(assetReportByStatus())->toBe(['in_stock' => 1, 'retired' => 1]);

    // A dimension the asset register does not carry reaches no asset (fail closed).
    $departmentReader = tenantUser($this->tenant, ['asset.view', 'analytics.reports']);
    app(AccessScopes::class)->assign($departmentReader, ['department' => [Department::factory()->create()->id]]);
    $this->actingAs($departmentReader);
    expect(assetReportTags())->toBe([]);

    // An unscoped reader with the same rights sees the whole register.
    $this->actingAs(tenantUser($this->tenant, ['asset.view', 'analytics.reports']));
    expect(assetReportTags())->toBe(['LT-A1', 'LT-A2', 'LT-B1', 'MB-A3', 'MB-B2']);
});

it('refuses the asset reports to a user without the asset right, and the report screens without an analytics right', function () {
    $library = app(ReportLibrary::class);
    $assetReader = tenantUser($this->tenant, ['asset.view', 'analytics.reports']);
    expect(array_keys(app(DatasetRegistry::class)->availableTo($assetReader)))->toContain('assets')
        ->and($library->availableTo($assetReader)->flatten(1)->pluck('key')->all())->toBe(['assets_assigned', 'assets_by_category']);
    $shared = $library->create('assets_by_category', $this->hr, shared: true);

    $noAssetRight = tenantUser($this->tenant, ['employee.view', 'analytics.reports', 'analytics.view']);
    $this->actingAs($noAssetRight);
    expect(app(DatasetRegistry::class)->availableTo($noAssetRight))->not->toHaveKey('assets')
        ->and($library->availableTo($noAssetRight)->flatten(1)->pluck('dataset')->all())->not->toContain('assets')
        ->and(fn () => $this->runner->execute('assets', ['fields' => ['asset_tag']], $noAssetRight))->toThrow(RuntimeException::class, 'cannot report on the Asset register dataset')
        ->and(fn () => $this->runner->run($shared, $noAssetRight))->toThrow(RuntimeException::class, 'cannot report on the Asset register dataset')
        ->and(fn () => $library->create('assets_by_category', $noAssetRight))->toThrow(RuntimeException::class, 'cannot report');

    $noAnalyticsRight = tenantUser($this->tenant, ['asset.view', 'asset.manage']);
    $this->actingAs($noAnalyticsRight);
    expect($noAnalyticsRight->can('create', Report::class))->toBeFalse()
        ->and($noAnalyticsRight->can('viewAny', Report::class))->toBeFalse()
        ->and($noAnalyticsRight->can('view', $shared))->toBeFalse();
    $this->get(ReportLibraryPage::getUrl())->assertForbidden();
    $this->get(ReportResource::getUrl('index'))->assertForbidden();
});
