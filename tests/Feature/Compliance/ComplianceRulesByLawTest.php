<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\RuleVerifications;
use App\Domain\Compliance\Support\ComplianceLaws;
use App\Domain\Compliance\Support\RuleParameters;
use App\Domain\Compliance\Support\RuleStandings;
use App\Filament\Resources\ComplianceRules\ComplianceRuleResource;
use App\Filament\Resources\ComplianceRules\Pages\ListComplianceRules;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| Owner, 2026-11-29: "compliance rules are created but hard to find — segregate them by compliance, with a clear
| definition of what is for what, and make the page beautiful". The rule versions are grouped by law (central, state-wise,
| other countries), each law is explained (what it is, the Act, who it covers, who pays, who runs it, what is in force
| today) and every version says where it stands today. A row opens one sheet with everything about the version.
*/

beforeEach(function () {
    $this->travelTo('2026-11-29 09:00:00');
    syncComplianceRules();
    $this->rule = fn (string $code, int $version, ?string $state = null) => ComplianceRule::query()->where('code', $code)->where('version', $version)
        ->when($state, fn ($q) => $q->where('state', $state), fn ($q) => $q->whereNull('state'))->sole();
});

it('says where every version stands today, choosing the version in force exactly as payroll does', function () {
    $rules = ComplianceRule::query()->get();
    $standings = RuleStandings::of($rules);
    $resolver = app(ComplianceRules::class);

    // The version marked "in force" is the one payroll resolves today, for every law and state.
    foreach ($rules->where('status', ComplianceRule::ACTIVE)->groupBy(fn ($r) => $r->jurisdiction.'|'.$r->code.'|'.$r->state) as $versions) {
        $first = $versions->first();
        $resolved = $resolver->resolve($first->code, now(), $first->state, $first->jurisdiction);
        $marked = $versions->filter(fn ($r) => $standings[$r->id]['key'] === 'in_force');
        expect($marked->pluck('id')->all())->toBe($resolved ? [$resolved->id] : [], "{$first->code} {$first->state}");
    }

    // Statutory audit 2026-11-29 (R3): EPF v3 corrects v2 from 17 Sep 2026 (EDLI ceiling, administration minimum);
    // statutory closure 2026-12-16 (D64): EPF v4 corrects v3 (September 2026 split by days).
    expect($standings[($this->rule)('EPF', 1)->id])->toMatchArray(['key' => 'replaced', 'label' => 'Replaced by v4'])
        ->and($standings[($this->rule)('EPF', 2)->id])->toMatchArray(['key' => 'replaced', 'label' => 'Replaced by v4'])
        ->and($standings[($this->rule)('EPF', 3)->id])->toMatchArray(['key' => 'replaced', 'label' => 'Replaced by v4'])
        ->and($standings[($this->rule)('EPF', 4)->id])->toMatchArray(['key' => 'in_force', 'label' => 'In force'])
        ->and($standings[($this->rule)('TDS', 1)->id])->toMatchArray(['key' => 'ended', 'label' => 'Ended 31 Mar 2026'])
        ->and($standings[($this->rule)('TDS', 2)->id]['key'])->toBe('replaced')
        // Statutory audit 2026-11-29 (R5): v4 corrects v3 from 1 Apr 2026.
        ->and($standings[($this->rule)('TDS', 3)->id]['key'])->toBe('replaced')
        // Statutory closure 2026-12-16: v5 corrects v4 (Income-tax Act, 2025 section numbers; home-loan interest).
        ->and($standings[($this->rule)('TDS', 4)->id]['key'])->toBe('replaced')
        ->and($standings[($this->rule)('TDS', 5)->id]['key'])->toBe('in_force')
        ->and($standings[($this->rule)('BONUS', 2)->id]['key'])->toBe('in_force')
        ->and($standings[($this->rule)('BONUS', 1)->id])->toMatchArray(['key' => 'ended', 'label' => 'Ended 20 Nov 2025'])
        // Statutory audit 2026-11-29 (R7): the confirmed Karnataka and Haryana LWF versions are in force.
        ->and($standings[($this->rule)('LWF', 2, 'KA')->id]['key'])->toBe('in_force')
        ->and($standings[($this->rule)('LWF', 1, 'HR')->id]['key'])->toBe('replaced')
        ->and($standings[($this->rule)('LWF', 5, 'HR')->id]['key'])->toBe('in_force')
        // Owner, 2026-11-29: gratuity follows the Code on Social Security from 21 Nov 2025, the Central Rules from 8 May 2026.
        ->and($standings[($this->rule)('GRATUITY', 1)->id])->toMatchArray(['key' => 'replaced', 'label' => 'Replaced by v3'])
        ->and($standings[($this->rule)('GRATUITY', 3)->id]['key'])->toBe('in_force');
    expect(app(ComplianceRules::class)->resolve('GRATUITY', '2025-11-20')->version)->toBe(1)
        ->and(app(ComplianceRules::class)->resolve('GRATUITY', '2026-01-31')->version)->toBe(4) // v4 corrects v2 (fixed-term, R4)
        ->and(app(ComplianceRules::class)->resolve('GRATUITY', now())->version)->toBe(3);

    // Before EPF v2 began, it was the upcoming version and v1 was in force.
    $earlier = RuleStandings::of($rules, now()->setDate(2026, 9, 1));
    expect($earlier[($this->rule)('EPF', 2)->id])->toMatchArray(['key' => 'upcoming', 'label' => 'Starts 17 Sep 2026'])
        ->and($earlier[($this->rule)('EPF', 1)->id]['key'])->toBe('in_force');
});

it('groups the laws as central, state-wise and other countries, each with a definition, its counts and what is in force', function () {
    $rules = ComplianceRule::query()->get();
    $laws = ComplianceLaws::overview($rules, RuleStandings::of($rules));

    // Every rule belongs to a law that is described, and every law is described in full.
    expect(array_keys($laws))->toEqualCanonicalizing($rules->pluck('code')->unique()->values()->all());
    foreach ($laws as $code => $law) {
        expect($law['summary'])->not->toBeEmpty($code)->and($law['acts'])->not->toBeEmpty($code)
            ->and($law['covers'])->not->toBeEmpty($code)->and($law['pays'])->not->toBeEmpty($code)->and($law['authority'])->not->toBeEmpty($code)
            ->and(array_key_exists($law['scope'], ComplianceLaws::SCOPES))->toBeTrue($code)
            ->and($law['total'])->toBe($rules->where('code', $code)->count());
    }

    expect(array_key_first($laws))->toBe('EPF')
        ->and($laws['EPF']['scope'])->toBe('central')->and($laws['EPF']['current']->version)->toBe(4)
        ->and($laws['PT']['scope'])->toBe('state')->and($laws['PT']['current'])->toBeNull()
        ->and($laws['PT']['states'])->toHaveKey('KA', 'Karnataka')->toHaveKey('MH', 'Maharashtra')
        ->and($laws['LWF']['proposed'])->toBe($rules->where('code', 'LWF')->where('status', ComplianceRule::PROPOSED)->count())
        ->and($laws['BONUS']['current']->version)->toBe(2)->and($laws['BONUS']['proposed'])->toBe(0)
        ->and($laws['SS']['scope'])->toBe('abroad')
        ->and(ComplianceLaws::place(ComplianceRule::query()->where('code', 'SS')->first()))->toBe('United Arab Emirates')
        ->and(ComplianceLaws::place(($this->rule)('PT', 1, 'KA')))->toBe('Karnataka')
        ->and(ComplianceLaws::place(($this->rule)('ESI', 1)))->toBe('All India');
});

it('shows one law at a time with its definition, narrows to a state, and clears the state when the law changes', function () {
    Filament::getPanel('admin')->boot();
    $tenant = provisionTenant();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['compliance.view']));
    $esi = ($this->rule)('ESI', 1);
    $epf = ($this->rule)('EPF', 2);
    $kaPt = ($this->rule)('PT', 1, 'KA');
    $mhPt = ($this->rule)('PT', 1, 'MH');

    Livewire::test(ListComplianceRules::class)
        ->assertSee('All rules, by law')->assertSee('Central laws')->assertSee('State-wise laws')->assertSee('Other countries')
        ->assertSee('What the words mean')
        ->assertCanSeeTableRecords([$esi, $epf, $kaPt])
        ->set('activeTab', 'esi')
        ->assertSee('Employees’ State Insurance (ESI)')->assertSee('Employees’ State Insurance Act, 1948')->assertSee('Code on Social Security, 2020')
        ->assertSee('In force today')->assertSee('Employee contribution')
        ->assertCanSeeTableRecords([$esi])->assertCanNotSeeTableRecords([$epf, $kaPt])
        ->set('activeTab', 'pt')
        ->assertSee('Article 276')->assertSee('Karnataka')
        ->assertCanSeeTableRecords([$kaPt, $mhPt])->assertCanNotSeeTableRecords([$esi])
        ->call('focusState', 'KA')
        ->assertSet('tableFilters.state.value', 'KA')
        ->assertCanSeeTableRecords([$kaPt])->assertCanNotSeeTableRecords([$mhPt])
        ->call('focusState', 'KA') // again: all states
        ->assertCanSeeTableRecords([$kaPt, $mhPt])
        ->call('focusState', 'KA')
        ->set('activeTab', 'lwf')
        ->assertSet('tableFilters.state.value', null)
        ->assertSet('tableGrouping', null)
        ->set('activeTab', 'all')
        ->assertSet('tableGrouping', 'code:asc');

    // A law can be linked to; an unknown one shows every rule.
    $this->get(ComplianceRuleResource::getUrl('index', ['tab' => 'pt']))->assertOk()->assertSee('Professional tax')->assertSee('Which states charge it');
    $this->get(ComplianceRuleResource::getUrl('index', ['tab' => 'nonsense']))->assertOk()->assertSee('All rules, by law');
});

it('opens one sheet per version with its law, standing, figures, source and trail', function () {
    $epf = ($this->rule)('EPF', 1);
    $html = view('filament.compliance.rule-sheet', ComplianceRuleResource::sheet($epf))->render();

    expect($html)->toContain('Provident fund (EPF)')->toContain('Replaced by v4')->toContain('Figures in this version')
        ->toContain('Employee contribution')->toContain('12%')->toContain('Where it comes from')->toContain('Verification trail')
        ->toContain('Evidence');

    // Draft and in-review versions list what still blocks verification.
    expect(ComplianceRuleResource::sheet(($this->rule)('ESI', 1))['gaps'])->not->toBeEmpty();
});

it('keeps changes and verification under Manage for platform administrators only, and opens a version on its row', function () {
    Filament::getPanel('admin')->boot();
    $esi = ($this->rule)('ESI', 1);

    $this->actingAs(platformAdmin());
    Livewire::test(ListComplianceRules::class)
        ->assertActionVisible(TestAction::make('view')->table($esi))
        ->assertActionVisible(TestAction::make('lawChange')->table($esi))
        ->assertActionVisible(TestAction::make('verify')->table($esi))
        ->mountAction(TestAction::make('view')->table($esi))
        ->assertActionMounted(TestAction::make('view')->table($esi))
        ->assertMountedActionModalSee('Figures in this version');

    $tenant = provisionTenant();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['compliance.view']));
    Livewire::test(ListComplianceRules::class)
        ->assertActionVisible(TestAction::make('view')->table($esi))
        ->assertActionHidden(TestAction::make('lawChange')->table($esi))
        ->assertActionHidden(TestAction::make('publishCorrection')->table($esi))
        ->assertActionHidden(TestAction::make('verify')->table($esi))
        ->assertActionHidden(TestAction::make('attachEvidence')->table($esi));
});

it('puts a proposed version in force from its date: by a platform administrator on screen, or by the pack over a loaded one', function () {
    Filament::getPanel('admin')->boot();
    // The statutory audit (2026-11-29, R7) put the pack's Karnataka LWF v2 in force: loaded as proposed here, as a
    // database from before that release has it.
    DB::table('compliance_rules')->where('code', 'LWF')->where('state', 'KA')->where('version', 2)->update(['status' => ComplianceRule::PROPOSED]);
    $kaLwf = ($this->rule)('LWF', 2, 'KA');
    $esi = ($this->rule)('ESI', 1);
    $admin = platformAdmin();

    $tenant = provisionTenant();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['compliance.view']));
    Livewire::test(ListComplianceRules::class)->assertActionHidden(TestAction::make('putInForce')->table($kaLwf));
    expect(fn () => app(RuleVerifications::class)->putInForce($kaLwf, tenantUser($tenant, ['*']), 'No'))->toThrow(RuntimeException::class, 'Only platform administrators');
    actAsTenant(null);

    $this->actingAs($admin);
    Livewire::test(ListComplianceRules::class)
        ->assertActionHidden(TestAction::make('putInForce')->table($esi)) // already in use
        ->callAction(TestAction::make('putInForce')->table($kaLwf), ['reason' => 'Karnataka Act 05 of 2025 is in force']);

    $kaLwf->refresh();
    expect($kaLwf->status)->toBe(ComplianceRule::ACTIVE)->and($kaLwf->verification_status)->toBe(ComplianceRule::REVIEW)
        ->and(app(ComplianceRules::class)->resolve('LWF', now(), 'KA')->is($kaLwf))->toBeTrue()
        ->and($kaLwf->verifications()->where('action', 'put_in_force')->sole()->actor_id)->toBe($admin->id)
        ->and(app(TenantContext::class)->bypass(fn () => AuditEvent::query()->where('action', 'STATUTORY_RULE_PUT_IN_FORCE')->where('entity_id', (string) $kaLwf->id)->exists()))->toBeTrue();
    expect(fn () => app(RuleVerifications::class)->putInForce($kaLwf, $admin, 'Again'))->toThrow(RuntimeException::class, 'already used by payroll');

    // A database that loaded gratuity v2 as proposed gets it in force from the pack (one way only).
    DB::table('compliance_rules')->where('code', 'GRATUITY')->where('version', 2)->update(['status' => ComplianceRule::PROPOSED]);
    syncComplianceRules();
    $v2 = ($this->rule)('GRATUITY', 2);
    expect($v2->status)->toBe(ComplianceRule::ACTIVE)
        ->and($v2->verifications()->where('action', 'put_in_force')->sole()->actor_label)->toBe('pack:in.php')
        ->and(($this->rule)('LWF', 5, 'HR')->status)->toBe(ComplianceRule::ACTIVE); // in force in the pack since the 2026-11-29 audit (R7)
});

it('shows a rule\'s amounts in its country\'s currency', function () {
    $uae = ComplianceRule::query()->where('code', 'SS')->firstOrFail();
    $rows = collect(ComplianceRuleResource::sheet($uae)['rows'])->keyBy('path');

    expect($rows['wage_ceiling'])->toMatchArray(['label' => 'Wage ceiling (AED a month)', 'text' => 'AED 70,000'])
        ->and($rows['round']['text'])->toBe('To the nearest dirham')
        ->and(view('filament.compliance.rule-sheet', ComplianceRuleResource::sheet($uae))->render())->not->toContain('₹')
        // India stays in rupees, in Indian grouping, outside a UAE rule as before.
        ->and(RuleParameters::describe('GRATUITY', 'ceiling', 2000000))->toBe('₹20,00,000')
        ->and(collect(ComplianceRuleResource::sheet(($this->rule)('EPF', 2))['rows'])->firstWhere('path', 'wage_ceiling')['text'])->toBe('₹25,000');
});
