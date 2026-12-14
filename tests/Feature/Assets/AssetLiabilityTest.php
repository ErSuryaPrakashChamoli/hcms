<?php

use App\Domain\Assets\Models\Asset;
use App\Domain\Assets\Models\AssetCategory;
use App\Domain\Assets\Models\AssetLiability;
use App\Domain\Assets\Services\AssetLiabilities;
use App\Domain\Assets\Services\Assets;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Services\Exits;
use App\Domain\Exit\Services\FinalSettlements;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Services\PermissionRegistry;
use App\Domain\Organisation\Models\Company;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\Assets\RelationManagers\LiabilitiesRelationManager;
use App\Filament\Resources\ExitCases\Pages\ViewExitCase;
use App\Filament\Resources\ExitCases\RelationManagers\AssetChargesRelationManager;
use App\Http\Controllers\ParityFileController;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| Capability matrix row L: asset loss and damage charges. A lost asset no longer leaves the exit clearance silently: it opens
| a charge to assess; HR assesses (amount, reason, evidence), recovers (through the full and final settlement, or directly)
| or waives it. Pending and open charges keep the asset clearance open and stop completion; open ones are settlement lines.
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    payrollCompany();
    $this->employee = salariedEmployee(600000, ['exit.resign', 'asset.own'], '2025-01-01', ['CONV' => 1600]);
    $this->assets = app(Assets::class);
    $this->charges = app(AssetLiabilities::class);
    $this->exits = app(Exits::class);
    $this->settlements = app(FinalSettlements::class);
    $this->laptop = $this->assets->receive(['asset_category_id' => AssetCategory::query()->where('code', 'LAPTOP')->value('id'), 'asset_tag' => 'LT-9', 'name' => 'Laptop', 'serial_number' => 'SN-9']);
    $this->assets->assign($this->laptop, $this->employee);
});

/** An open resignation in clearance with every stage but the asset stage not applicable. */
function alLeaving(): ExitCase
{
    $case = app(Exits::class)->initiate(test()->employee, 'resignation', 'Moving on', '2026-09-21', '2026-10-21', 30, test()->hr);
    app(Exits::class)->startClearance($case, test()->hr);
    foreach ($case->clearances()->where('stage', '!=', 'asset')->get() as $stage) {
        app(Exits::class)->markNotApplicable($stage, test()->hr, 'n/a');
    }

    return $case->refresh();
}

it('opens a charge to assess when an assigned asset is lost, which keeps the exit clearance open (the defect)', function () {
    $case = alLeaving();
    $this->assets->markLost($this->laptop->refresh(), 'Stolen from the car', $this->hr);

    $charge = AssetLiability::query()->sole();
    expect($charge->status)->toBe('pending')->and($charge->kind)->toBe('lost')->and($charge->employee_id)->toBe($this->employee->id)
        ->and($charge->amount)->toBeNull()->and($charge->open_key)->toBe('asset:'.$this->laptop->id)
        ->and($this->assets->clearanceFor($this->employee))->toHaveCount(0); // custody closed, as before

    // Before: nothing in custody, so the stage cleared. Now the charge keeps it open, and the exit from completing.
    $stage = $case->clearances()->where('stage', 'asset')->firstOrFail();
    expect(fn () => $this->exits->clearStage($stage, $this->hr, 'ok'))->toThrow(RuntimeException::class, 'Asset charges still open: Laptop [LT-9] lost, to assess')
        ->and(fn () => $this->exits->markNotApplicable($stage, $this->hr, 'n/a'))->toThrow(RuntimeException::class, 'Asset charges still open');

    // The settlement names it and refuses approval while it is still to assess.
    $settlement = $this->settlements->calculate($case, $this->hr);
    expect($settlement->inputs['asset_charges_to_assess'])->toBe([$charge->reference().' LT-9'])
        ->and($settlement->lines->pluck('code'))->not->toContain('ASSET_LIABILITY')
        ->and(fn () => $this->settlements->approve($settlement, $this->hr))->toThrow(RuntimeException::class, 'still to assess');
});

it('recovers an assessed charge through the approved settlement, then lets the clearance and the exit finish', function () {
    $case = alLeaving();
    $this->assets->markLost($this->laptop->refresh(), 'Stolen', $this->hr);
    $charge = AssetLiability::query()->sole();

    expect(fn () => $this->charges->assess($charge, 0, 'x', $this->hr))->toThrow(RuntimeException::class, 'more than 0')
        ->and(fn () => $this->charges->assess($charge, 100, ' ', $this->hr))->toThrow(RuntimeException::class, 'reason');
    $this->charges->assess($charge, 15000, 'Book value of the laptop', $this->hr);
    expect($charge->refresh()->status)->toBe('open')->and((float) $charge->amount)->toBe(15000.0)->and($charge->assessed_by)->toBe($this->hr->id);

    // Still open: the stage waits for the recovery.
    $stage = $case->clearances()->where('stage', 'asset')->firstOrFail();
    expect(fn () => $this->exits->clearStage($stage, $this->hr, 'ok'))->toThrow(RuntimeException::class, 'Laptop [LT-9] lost, 15,000.00');

    $settlement = $this->settlements->calculate($case, $this->hr);
    $line = $settlement->lines->firstWhere('code', 'ASSET_LIABILITY');
    expect((float) $line->amount)->toBe(15000.0)->and($line->type)->toBe('deduction')->and($line->name)->toBe('Asset loss: Laptop [LT-9]')
        ->and($line->basis['liability_id'])->toBe($charge->id);

    // Re-assessed after the calculation: refused until recalculated.
    $this->charges->assess($charge, 12000, 'Depreciated value', $this->hr);
    expect(fn () => $this->settlements->approve($settlement->refresh(), $this->hr))->toThrow(RuntimeException::class, 'recalculate');
    $settlement = $this->settlements->calculate($case->refresh(), $this->hr);
    $this->settlements->approve($settlement, $this->hr, 'Checked');

    expect($charge->refresh()->status)->toBe('recovered')->and($charge->recovered_via)->toBe('settlement')
        ->and($charge->final_settlement_id)->toBe($settlement->id)->and($charge->open_key)->toBeNull()
        ->and(fn () => $this->charges->waive($charge, 'Too late', $this->hr))->toThrow(RuntimeException::class, 'already closed');

    $this->exits->clearStage($stage->refresh(), $this->hr, 'Recovered in the settlement');
    $this->exits->complete($case->refresh(), $this->hr);
    expect($case->refresh()->status)->toBe('completed');

    // History: every step audited with its reason.
    $reasons = AuditEvent::query()->withoutGlobalScopes()->where('entity_type', $charge->getMorphClass())->where('entity_id', (string) $charge->id)->pluck('reason')->all();
    expect($reasons)->toContain('Asset reported lost', 'Book value of the laptop', 'Depreciated value', 'Recovered in the full & final settlement');
});

it('records a damage charge with evidence for someone who held the asset, waives or recovers it directly', function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->assets->returnAsset($this->laptop->refresh(), 'damaged', 'Screen cracked', $this->hr);
    $stranger = employeeWithUser(null, ['asset.own']);

    expect(fn () => $this->charges->record($this->laptop, $stranger, 'damaged', 500, 'x', $this->hr))->toThrow(RuntimeException::class, 'never held')
        ->and(fn () => $this->charges->record($this->laptop, $this->employee, 'stolen', 500, 'x', $this->hr))->toThrow(RuntimeException::class, 'lost or damaged')
        ->and(fn () => $this->charges->record($this->laptop, $this->employee, 'damaged', 'abc', 'x', $this->hr))->toThrow(RuntimeException::class, 'amount');

    // A file that is not what it says is refused and removed.
    Storage::disk('local')->put('asset-liabilities/fake.pdf', '<html><script>x</script></html>');
    expect(fn () => $this->charges->record($this->laptop, $this->employee, 'damaged', 8000, 'Screen replacement', $this->hr, 'asset-liabilities/fake.pdf', 'quote.pdf'))->toThrow(RuntimeException::class);
    Storage::disk('local')->assertMissing('asset-liabilities/fake.pdf');
    expect(AssetLiability::query()->count())->toBe(0);

    Storage::disk('local')->put('asset-liabilities/quote.pdf', "%PDF-1.4\n%test\n");
    $charge = $this->charges->record($this->laptop, $this->employee, 'damaged', 8000.5, 'Screen replacement', $this->hr, 'asset-liabilities/quote.pdf', 'quote.pdf');
    expect($charge->status)->toBe('open')->and((float) $charge->amount)->toBe(8000.5)->and($charge->evidence_name)->toBe('quote.pdf')
        ->and($charge->evidence_path)->toStartWith('tenants/'.$this->tenant->id.'/asset-liabilities/'.$charge->id.'/')
        ->and(fn () => $this->charges->record($this->laptop, $this->employee, 'damaged', 10, 'Again', $this->hr))->toThrow(RuntimeException::class, 'already open');
    Storage::disk('local')->assertExists($charge->evidence_path);

    // The evidence is served to HR and to the employee, never to a stranger.
    $url = ParityFileController::url('asset-liability', $charge, 0);
    $this->get($url)->assertOk();
    $this->actingAs($this->employee->user)->get($url)->assertOk();
    $this->actingAs($stranger->user)->get($url)->assertForbidden();
    $this->actingAs($this->hr);

    expect(fn () => $this->charges->markRecovered($charge, '', $this->hr))->toThrow(RuntimeException::class, 'reference');
    $this->charges->markRecovered($charge, 'UTR 123456', $this->hr);
    expect($charge->refresh()->status)->toBe('recovered')->and($charge->recovered_via)->toBe('direct')->and($charge->closed_note)->toBe('UTR 123456');

    // A second charge on the same asset can be waived with a reason; nothing then reaches the settlement.
    $again = $this->charges->record($this->laptop, $this->employee, 'damaged', 300, 'Missing charger', $this->hr);
    expect(fn () => $this->charges->waive($again, '', $this->hr))->toThrow(RuntimeException::class, 'reason');
    $this->charges->waive($again, 'Goodwill', $this->hr);
    expect($again->refresh()->status)->toBe('waived')->and($this->charges->unresolvedFor($this->employee->id))->toHaveCount(0)
        ->and(AssetLiability::query()->count())->toBe(2); // history kept
});

it('keeps a cleared exit from completing while a charge recorded afterwards is open', function () {
    $case = alLeaving();
    $this->assets->returnAsset($this->laptop->refresh(), 'damaged', 'Keyboard broken', $this->hr);
    $this->exits->clearStage($case->clearances()->where('stage', 'asset')->firstOrFail(), $this->hr, 'Returned');
    expect($case->refresh()->status)->toBe('settlement');

    $charge = $this->charges->record($this->laptop, $this->employee, 'damaged', 1200, 'Keyboard replacement', $this->hr);
    expect(fn () => $this->exits->complete($case->refresh(), $this->hr, false))->toThrow(RuntimeException::class, 'Asset charges still open: Laptop [LT-9] damaged, 1,200.00');
    $this->charges->waive($charge, 'Wear and tear', $this->hr);
    $this->exits->complete($case->refresh(), $this->hr, false);
    expect($case->refresh()->status)->toBe('completed');
});

it('closes a loss charge when the asset is found', function () {
    $this->assets->markLost($this->laptop->refresh(), 'Left in a taxi', $this->hr);
    $this->assets->found($this->laptop->refresh(), 'Returned by the taxi company', $this->hr);

    $charge = AssetLiability::query()->sole();
    expect($charge->status)->toBe('waived')->and($charge->closed_note)->toContain('Asset found')->and($charge->open_key)->toBeNull()
        ->and($this->laptop->refresh()->status)->toBe('in_stock');
});

it('needs asset.liability in scope, never on one\'s own charge, and grants it to the asset and HR roles', function () {
    $this->assets->markLost($this->laptop->refresh(), 'Lost', $this->hr);
    $charge = AssetLiability::query()->sole();
    $assetClerk = tenantUser($this->tenant, ['asset.view', 'asset.manage', 'asset.assign']);
    $other = Company::factory()->create();
    $scoped = tenantUser($this->tenant, ['asset.liability', 'asset.view']);
    app(AccessScopes::class)->assign($scoped, ['company' => [$other->id]], 'Other company');
    $own = Role::factory()->create();
    $own->permissions()->sync(app(PermissionRegistry::class)->idsMatching(['asset.liability']));
    $this->employee->user->roles()->attach($own);
    $self = $this->employee->user->fresh();

    expect(fn () => $this->charges->assess($charge, 100, 'x', $assetClerk))->toThrow(RuntimeException::class, 'cannot act')
        ->and(fn () => $this->charges->waive($charge, 'x', $scoped))->toThrow(RuntimeException::class, 'cannot act')
        ->and(fn () => $this->charges->waive($charge, 'Mine', $self))->toThrow(RuntimeException::class, 'cannot act')
        ->and(fn () => $this->charges->record($this->laptop, $this->employee, 'lost', 100, 'x', $self))->toThrow(RuntimeException::class, 'cannot record');

    $keys = fn (string $slug) => Role::query()->where('slug', $slug)->firstOrFail()->permissions()->pluck('key')->all();
    expect(config('humiq.permissions.asset'))->toHaveKey('asset.liability')
        ->and($keys('asset-admin'))->toContain('asset.liability')
        ->and($keys('tenant-hr-admin'))->toContain('asset.liability')
        ->and($keys('hr-manager'))->toContain('asset.liability')
        ->and($keys('employee'))->not->toContain('asset.liability');
});

it('shows charges on the asset and the exit case, and records one from the asset page', function () {
    $this->assets->returnAsset($this->laptop->refresh(), 'damaged', 'Dented', $this->hr);
    Livewire::test(ViewAsset::class, ['record' => $this->laptop->id])
        ->assertActionVisible('recordCharge')
        ->callAction('recordCharge', ['employee_id' => $this->employee->id, 'kind' => 'damaged', 'amount' => 2500, 'reason' => 'Dent repair'])
        ->assertHasNoActionErrors();
    $charge = AssetLiability::query()->sole();
    expect((float) $charge->amount)->toBe(2500.0)->and($charge->kind)->toBe('damaged');

    Livewire::test(LiabilitiesRelationManager::class, ['ownerRecord' => $this->laptop->refresh(), 'pageClass' => ViewAsset::class])
        ->assertCanSeeTableRecords([$charge])->assertTableActionVisible('waiveCharge', $charge)->assertTableActionVisible('recoveredCharge', $charge)
        ->callTableAction('waiveCharge', $charge, ['reason' => 'First time'])->assertHasNoTableActionErrors();
    expect($charge->refresh()->status)->toBe('waived');

    $case = $this->exits->initiate($this->employee, 'resignation', 'Moving on', '2026-09-21', '2026-10-21', 30, $this->hr);
    Livewire::test(AssetChargesRelationManager::class, ['ownerRecord' => $case, 'pageClass' => ViewExitCase::class])
        ->assertCanSeeTableRecords([$charge])->assertTableActionHidden('waiveCharge', $charge);

    // The employee does not record charges.
    $this->actingAs($this->employee->user);
    expect(Asset::query()->whereKey($this->laptop->id)->exists())->toBeTrue();
    expect($this->employee->user->can('asset.liability'))->toBeFalse();
});
