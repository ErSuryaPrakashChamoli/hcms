<?php

use App\Domain\Ai\Services\ConfigurationSearch;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Filament\Pages\ConfigurationFinder;
use App\Filament\Pages\SetupCentre;
use App\Filament\Resources\TenantSettings\TenantSettingResource;
use Filament\Facades\Filament;
use Livewire\Livewire;

/* Owner, 2026-12-07: the configuration finder names a setting as Setup does and opens Setup on the step that holds it. */

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    Filament::getPanel('admin')->boot();
});

it('lists a setting under Setup’s heading and name, linked to its step on Setup', function () {
    $page = Livewire::test(ConfigurationFinder::class);
    $pay = collect($page->instance()->browseGroups())->firstWhere('key', 'pay');
    $set = collect($pay['sets'])->firstWhere('label', 'Salary changes');
    $item = collect($set['items'])->firstWhere('label', 'People needed to change pay');

    expect($item)->not->toBeNull()
        ->and($item['url'])->toBe(SetupCentre::getUrl(['module' => 'payroll', 'setting' => CompensationDuties::SETTING]))
        ->and(collect($pay['sets'])->flatMap(fn (array $s) => array_column($s['items'], 'label')))->not->toContain('Approval people');
    expect(ConfigurationSearch::settingName(CompensationDuties::SETTING))->toBe(['group' => 'Salary changes', 'label' => 'People needed to change pay']);
});

it('finds a setting by the words of its Setup name and choices', function () {
    $search = app(ConfigurationSearch::class);
    expect($search->settings('people needed'))->toContain(CompensationDuties::SETTING)
        ->and($search->settings('approvers'))->toContain(CompensationDuties::SETTING);

    $matches = collect(Livewire::test(ConfigurationFinder::class)->set('term', 'approver')->instance()->browseGroups()[0]['sets'])
        ->flatMap(fn (array $s) => array_column($s['items'], 'label'));
    expect($matches)->toContain('People needed to change pay');
});

it('opens Setup on the step that holds the setting', function () {
    $page = Livewire::withQueryParams(['module' => 'payroll', 'setting' => CompensationDuties::SETTING])->test(SetupCentre::class)->assertOk()->assertSee('People needed to change pay');
    $wizard = $page->instance()->form->getComponents()[0];
    $steps = array_values($wizard->getChildComponents());

    expect($steps[$wizard->getStartStep() - 1]->getLabel())->toBe('Salary changes');

    $plain = Livewire::withQueryParams(['module' => 'payroll'])->test(SetupCentre::class);
    expect($plain->instance()->form->getComponents()[0]->getStartStep())->toBe(1);
});

it('keeps the plain settings list for a setting Setup does not list, and shows nothing to someone who may not see settings', function () {
    $outside = collect(array_keys(config('humiq.settings')))->first(fn (string $key) => ConfigurationSearch::setupSetting($key) === null);
    expect($outside)->not->toBeNull()
        ->and(ConfigurationSearch::settingName($outside))->toBe(ConfigurationSearch::settingParts($outside));

    $items = collect(Livewire::test(ConfigurationFinder::class)->instance()->modules)->flatMap(fn (array $m) => $m['items'])->keyBy(fn (array $i) => $i['key'] ?? $i['url']);
    expect($items[$outside]['url'])->toBe(TenantSettingResource::getUrl('index').'?search='.urlencode($outside));

    $this->actingAs(tenantUser($this->tenant, ['organisation.view']));
    expect(SetupCentre::settingUrl(CompensationDuties::SETTING))->toBeNull()
        ->and(collect(Livewire::test(ConfigurationFinder::class)->instance()->modules)->flatMap(fn (array $m) => $m['items'])->where('setting', true)->all())->toBe([]);
});
