<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\StateLevyChange;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\RuleVerifications;
use App\Domain\Compliance\Services\StateLevyChanges;
use App\Domain\Compliance\Support\RuleParameters;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Website\Support\CalculatorRules;
use App\Filament\Pages\StatePtLwf;
use App\Filament\Resources\ComplianceRules\Pages\ListComplianceRules;
use App\Filament\Support\Compliance\RuleParameterFields;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| Owner, 2026-11-29: "since all the compliance of Indian labour law (PF, ESI, PT, LWF, gratuity) is hard-coded, what if the
| law changes — how can I modify it". Platform administrators change it on screen, in a normal form filled with the values
| in force: Law change (a new version from a date), Correct this version, Add rule for a state, State PT & LWF switches;
| the Labour Code wage definition is a dated rule too, and the website calculator reads the rules.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-29 09:00:00');
    syncComplianceRules();
    $this->workflow = app(RuleVerifications::class);
    $this->admin = platformAdmin();
    $this->reviewer = platformAdmin();
    $this->bypass = fn (callable $fn) => app(TenantContext::class)->bypass($fn);
    // The ESI version in force (v2 since the 29 Nov 2026 audit corrected v1); law changes here follow it.
    $this->esi = app(ComplianceRules::class)->resolve('ESI', today());
    $this->v = (int) $this->esi->version;
});

it('turns every rule in the pack into a form and back without changing a value, and finds nothing wrong with any', function () {
    foreach (require database_path('data/compliance/in.php') as $rule) {
        $payload = $rule['parameters'];
        $state = RuleParameterFields::fill($rule['code'], $payload);
        // The browser sends every value back as text and repeater rows under their own keys.
        $text = function ($v) use (&$text) {
            if (is_array($v)) {
                return collect($v)->mapWithKeys(fn ($x, $k) => [is_int($k) ? 'row-'.$k : $k => $text($x)])->all();
            }

            return $v === null || is_bool($v) ? $v : (string) $v;
        };

        expect(json_encode(RuleParameterFields::payload($rule['code'], $text($state), $payload), JSON_PRESERVE_ZERO_FRACTION))
            ->toBe(json_encode($payload, JSON_PRESERVE_ZERO_FRACTION), "{$rule['code']} {$rule['name']} v{$rule['version']}")
            ->and(RuleParameters::problems($rule['code'], $payload))->toBe([]);
    }

    $ka = ComplianceRule::query()->where('code', 'PT')->where('state', 'MH')->sole();
    expect(RuleParameters::rows('PT', $ka->payload())[0])->toMatchArray(['label' => 'Slabs', 'text' => 'up to ₹7,500: ₹0 · up to ₹10,000: ₹175 · above: ₹200'])
        ->and(RuleParameters::describe('GRATUITY', 'ceiling', 2000000))->toBe('₹20,00,000')
        ->and(RuleParameters::describe('EPF', 'employee_rate', 0.12))->toBe('12%')
        ->and(RuleParameters::problems('PT', ['slabs' => [[10000, 0], [null, 200], [20000, 300]]]))->toContain('Slabs: only the last row can leave “up to” blank (and above).')
        ->and(RuleParameters::problems('ESI', ['employee_rate' => 1.5]))->toBe(['Employee contribution: give a percentage from 0 to 100.']);
});

it('publishes a law change as a new version from its date, leaving earlier months on the old one', function () {
    $payload = ['wage_ceiling' => 25000] + $this->esi->payload();
    $v2 = ($this->bypass)(fn () => $this->workflow->publishLawChange($this->esi, $payload, '2027-04-01', 'ESIC notification S.O. 1234(E): wage ceiling ₹25,000 from 1 April 2027', $this->admin, 'https://www.esic.gov.in/notification.pdf'));

    $rules = app(ComplianceRules::class);
    expect($v2->version)->toBe($this->v + 1)->and($v2->status)->toBe('active')->and($v2->verification_status)->toBe('draft')
        ->and($v2->corrects_rule_id)->toBeNull()->and($v2->source_url)->toBe('https://www.esic.gov.in/notification.pdf')
        ->and($rules->resolve('ESI', '2027-03-31')->version)->toBe($this->v)
        ->and($rules->resolve('ESI', '2027-04-01')->version)->toBe($this->v + 1)
        ->and($rules->resolve('ESI', '2027-04-01')->param('wage_ceiling'))->toBe(25000)
        ->and($this->esi->fresh()->checksumIntact())->toBeTrue()
        ->and($v2->verifications()->where('action', 'created')->value('notes'))->toContain('Law change from 2027-04-01 (follows '.$this->esi->label().')')
        ->and(($this->bypass)(fn () => AuditEvent::query()->where('action', 'STATUTORY_RULE_CREATED')->where('entity_id', (string) $v2->id)->exists()))->toBeTrue();

    // A law change applies after the version it follows, changes something, has a reason and sound values, by a platform administrator.
    $publish = fn (array $p, string $from, string $reason = 'Notification', $by = null) => ($this->bypass)(fn () => $this->workflow->publishLawChange($this->esi, $p, $from, $reason, $by ?? $this->admin));
    expect(fn () => $publish($payload, $this->esi->effective_from->toDateString()))->toThrow(RuntimeException::class, 'takes effect after the version it follows')
        ->and(fn () => $publish($this->esi->payload(), '2027-06-01'))->toThrow(RuntimeException::class, 'Nothing has changed')
        ->and(fn () => $publish($payload, '2027-06-01', ' '))->toThrow(RuntimeException::class, 'under which Act')
        ->and(fn () => $publish(['employee_rate' => 7.5] + $payload, '2027-06-01'))->toThrow(RuntimeException::class, 'percentage from 0 to 100')
        ->and(fn () => $publish(['wage_ceiling' => 30000] + $payload, '2027-04-01'))->toThrow(RuntimeException::class, 'already takes effect on 1 Apr 2027')
        ->and(fn () => $publish($payload, '2027-06-01', 'x', tenantUser(provisionTenant(), ['*'])))->toThrow(RuntimeException::class, 'platform administrators');
});

it('holds a law change back from payroll until a second platform administrator verifies it, when asked to', function () {
    $v2 = ($this->bypass)(fn () => $this->workflow->publishLawChange($this->esi, ['wage_ceiling' => 25000] + $this->esi->payload(), '2027-04-01', 'Wage ceiling raised', $this->admin, afterVerification: true));
    expect($v2->status)->toBe('proposed')->and(app(ComplianceRules::class)->resolve('ESI', '2027-05-01')->version)->toBe($this->v);

    ($this->bypass)(function () use ($v2) {
        $this->workflow->submit($v2, ['source_url' => 'https://www.esic.gov.in/n.pdf', 'source_title' => 'ESIC notification', 'effective_date' => '2027-04-01', 'retrieved_at' => '2026-11-29',
            'requirement_text' => 'The wage ceiling is ₹25,000', 'mapping' => array_fill_keys(array_keys($v2->payload()), 'Quoted clause')], $this->admin);
        $this->workflow->attachEvidence($v2, '%PDF-1.4 notification', 'n.pdf', '2026-11-29', null, $this->admin);
        $this->workflow->verify($v2->fresh(), $this->reviewer, 'Matches the gazette');
    });
    expect($v2->fresh()->status)->toBe('active')->and(app(ComplianceRules::class)->resolve('ESI', '2027-05-01')->version)->toBe($this->v + 1);
});

it('changes the Labour Code wage definition from a date: PF, ESI and gratuity wages follow it', function () {
    expect(CodeWages::definition('2026-11-29'))->toBe(['core' => ['basic', 'da', 'retaining'], 'share' => 0.5, 'rule' => 'Wages under the Labour Codes v1'])
        ->and(CodeWages::inForce('2025-11-20'))->toBeFalse()
        ->and(CodeWages::of(10000, 40000, '2026-11-29'))->toBe(20000.0);

    $rule = ComplianceRule::query()->where('code', CodeWages::RULE)->sole();
    ($this->bypass)(fn () => $this->workflow->publishLawChange($rule, ['core' => ['basic', 'da'], 'share' => 0.4], '2027-04-01', 'Amendment to s.2(88)', $this->admin));

    // Other pay above 40% of the total is added back: wages = max(core, 60% × total).
    expect(CodeWages::of(10000, 40000, '2027-03-31'))->toBe(20000.0)
        ->and(CodeWages::of(10000, 40000, '2027-04-01'))->toBe(24000.0)
        ->and(CodeWages::of(30000, 40000, '2027-04-01'))->toBe(30000.0)
        ->and(CodeWages::isCore('retaining', '2027-04-01'))->toBeFalse()
        ->and(CodeWages::isCore('retaining', '2027-03-31'))->toBeTrue();
});

it('falls back to the release default for the wage definition before the rule packs are loaded', function () {
    ComplianceRule::withoutEvents(fn () => ComplianceRule::query()->where('code', CodeWages::RULE)->update(['status' => 'proposed']));
    app(ComplianceRules::class)->forget();

    expect(CodeWages::definition('2026-11-29'))->toBe(['core' => ['basic', 'da', 'retaining'], 'share' => 0.5, 'rule' => null])
        ->and(CodeWages::inForce('2025-11-20'))->toBeFalse();
});

it('switches a state\'s professional tax or LWF on or off from a date, keeping earlier months, with an audited reason', function () {
    $levies = app(StateLevies::class);
    $changes = app(StateLevyChanges::class);

    // Odisha: PT until 31 Mar 2026 (catalogue), brought back from 1 Apr 2027 (on screen) — once a second platform
    // administrator verifies it (AUD-01, R2); the person who recorded it cannot.
    $change = ($this->bypass)(fn () => $changes->record('OD', 'PT', true, '2027-04-01', 'Odisha professional tax re-enacted', 'https://odishatax.gov.in/pt', $this->admin));
    expect($change->status)->toBe('pending')->and($levies->pt('OD', '2027-04-01'))->toBeFalse()
        ->and($levies->pending('OD', 'PT')->is($change))->toBeTrue()
        ->and(fn () => $changes->record('OD', 'PT', true, '2027-06-01', 'Again', null, $this->admin))->toThrow(RuntimeException::class, 'already waiting for verification')
        ->and(fn () => $changes->verify($change, $this->admin, 'Checked'))->toThrow(RuntimeException::class, 'second platform administrator');
    ($this->bypass)(fn () => $changes->verify($change, $this->reviewer, 'Checked against the Act'));
    expect($change->fresh()->status)->toBe('verified')->and($change->fresh()->verified_by)->toBe($this->reviewer->id)
        ->and($levies->pt('OD', '2026-01-01'))->toBeTrue()
        ->and($levies->pt('OD', '2026-06-01'))->toBeFalse()
        ->and($levies->pt('OD', '2027-04-01'))->toBeTrue()
        ->and($levies->shipped('OD', 'PT', '2027-04-01'))->toBeFalse()
        ->and($levies->change('OD', 'PT', '2027-05-01')->is($change))->toBeTrue()
        ->and($levies->history('OD'))->toHaveCount(1)
        ->and(($this->bypass)(fn () => AuditEvent::query()->where('action', 'STATUTORY_STATE_LEVY_CHANGED')->whereNull('tenant_id')->where('reason', 'Odisha professional tax re-enacted')->exists()))->toBeTrue()
        ->and(fn () => $change->fresh()->update(['levied' => false]))->toThrow(RuntimeException::class, 'never edited')
        ->and(fn () => $changes->reject($change->fresh(), $this->reviewer, 'x'))->toThrow(RuntimeException::class, 'already verified');

    // Uttar Pradesh brings in an LWF: once verified, the state picker and the website see it from the date. A rejected
    // change never applies.
    $rejected = ($this->bypass)(fn () => $changes->record('UP', 'LWF', true, '2026-12-01', 'Mistaken', null, $this->admin));
    ($this->bypass)(fn () => $changes->reject($rejected, $this->reviewer, 'No such Act'));
    expect($levies->lwf('UP', '2026-12-15'))->toBeFalse();
    $up = ($this->bypass)(fn () => $changes->record('UP', 'LWF', true, '2026-12-01', 'UP Labour Welfare Fund Act', null, $this->admin));
    ($this->bypass)(fn () => $changes->verify($up, $this->reviewer, 'Gazette checked'));
    expect($levies->options('2026-12-15')['UP'])->toBe('Uttar Pradesh — LWF, no PT')
        ->and($levies->options('2026-11-29')['UP'])->toBe('Uttar Pradesh — no PT, no LWF');

    expect(fn () => $changes->record('KA', 'PT', true, '2026-12-01', 'x', null, $this->admin))->toThrow(RuntimeException::class, 'already charged in Karnataka')
        ->and(fn () => $changes->record('KA', 'PT', false, '2026-12-01', ' ', null, $this->admin))->toThrow(RuntimeException::class, 'reason')
        ->and(fn () => $changes->record('ZZ', 'PT', false, '2026-12-01', 'x', null, $this->admin))->toThrow(RuntimeException::class, 'state or union territory')
        ->and(fn () => $changes->record('KA', 'PT', false, '2026-12-01', 'x', null, tenantUser(provisionTenant(), ['*'])))->toThrow(RuntimeException::class, 'platform administrators');
});

it('adds the first rule for a state and switches the state on from its date — at once, or at verification when it waits', function () {
    $template = ComplianceRule::query()->where('code', 'LWF')->where('state', 'MH')->sole();
    $payload = ['months' => [6, 12], 'employee_amount' => 20, 'employer_amount' => 40, 'wage_ceiling' => null];
    $up = ($this->bypass)(fn () => $this->workflow->publishStateRule('LWF', 'UP', $payload, '2027-01-01', 'Labour welfare fund – Uttar Pradesh', 'UP LWF Act, 2026', $this->admin));

    expect($up->version)->toBe(1)->and($up->state)->toBe('UP')->and($up->authority)->toBe('STATE_LWF')->and($up->status)->toBe('active')
        // Published at once by one administrator: the state's switch waits for a second one (AUD-01, R2).
        ->and(app(StateLevies::class)->lwf('UP', '2027-01-01'))->toBeFalse()
        ->and(app(StateLevies::class)->pending('UP', 'LWF')?->levied)->toBeTrue()
        ->and(app(ComplianceRules::class)->resolve('LWF', '2027-01-01', 'UP')->is($up))->toBeTrue()
        ->and(fn () => ($this->bypass)(fn () => $this->workflow->publishStateRule('LWF', 'MH', $template->payload(), '2027-01-01', 'x', 'y', $this->admin)))->toThrow(RuntimeException::class, 'already has Labour welfare fund – Maharashtra v1')
        ->and(fn () => ($this->bypass)(fn () => $this->workflow->publishStateRule('EPF', 'UP', $payload, '2027-01-01', 'x', 'y', $this->admin)))->toThrow(RuntimeException::class, 'professional tax or labour welfare fund');
    ($this->bypass)(fn () => app(StateLevyChanges::class)->verify(app(StateLevies::class)->pending('UP', 'LWF'), $this->reviewer, 'Act checked'));
    expect(app(StateLevies::class)->lwf('UP', '2026-12-31'))->toBeFalse()->and(app(StateLevies::class)->lwf('UP', '2027-01-01'))->toBeTrue();

    // Professional tax for Uttar Pradesh that waits for verification: the state stays off until then.
    $pt = ($this->bypass)(fn () => $this->workflow->publishStateRule('PT', 'UP', ['slabs' => [[20000, 0], [null, 200]]], '2027-01-01', 'Professional tax – Uttar Pradesh', 'UP PT Act', $this->admin, afterVerification: true));
    expect($pt->status)->toBe('proposed')->and(app(StateLevies::class)->pt('UP', '2027-02-01'))->toBeFalse();
    ($this->bypass)(function () use ($pt) {
        $this->workflow->submit($pt, ['source_url' => 'https://up.gov.in/pt.pdf', 'source_title' => 'UP PT Act', 'effective_date' => '2027-01-01', 'retrieved_at' => '2026-11-29',
            'requirement_text' => 'Slabs', 'mapping' => ['slabs' => 'Schedule']], $this->admin);
        $this->workflow->attachEvidence($pt, '%PDF-1.4 UP PT', 'pt.pdf', '2026-11-29', null, $this->admin);
        $this->workflow->verify($pt->fresh(), $this->reviewer, 'Matches the Act');
    });
    // Verified by the second administrator, the switch is verified with it.
    expect(app(StateLevies::class)->pt('UP', '2027-02-01'))->toBeTrue()
        ->and(StateLevyChange::query()->where('state', 'UP')->where('levy', 'PT')->value('reason'))->toBe('Rule Professional tax – Uttar Pradesh v1 verified')
        ->and(StateLevyChange::query()->where('state', 'UP')->where('levy', 'PT')->value('status'))->toBe('verified');
});

it('feeds the website calculator from the rules in force, refreshed when a rule changes', function () {
    expect(CalculatorRules::ctc())->toMatchArray(['pf_rate' => 0.12, 'pf_ceiling' => 25000, 'esi_ceiling' => 21000, 'esi_employee' => 0.0075, 'code_share' => 0.5, 'pf_from' => '17 September 2026'])
        ->and(CalculatorRules::percent(CalculatorRules::value('gratuity')))->toBe('4.81%');

    ($this->bypass)(fn () => $this->workflow->publishLawChange($this->esi, ['wage_ceiling' => 25000] + $this->esi->payload(), '2026-11-29', 'Wage ceiling raised', $this->admin));
    expect(CalculatorRules::value('esi_ceiling'))->toBe(25000);

    $change = ($this->bypass)(fn () => app(StateLevyChanges::class)->record('UP', 'PT', true, '2026-11-01', 'UP PT Act', null, $this->admin));
    expect(CalculatorRules::states()['UP']['pt'])->toBeFalse();   // waiting for the second administrator
    ($this->bypass)(fn () => app(StateLevyChanges::class)->verify($change, $this->reviewer, 'Checked'));
    expect(CalculatorRules::states()['UP']['pt'])->toBeNull()   // charged, no rule held yet
        ->and(CalculatorRules::states()['DL']['pt'])->toBeFalse();
});

it('shows State PT & LWF to people who may see the rules and lets only platform administrators change a state', function () {
    Filament::getPanel('admin')->boot();
    $this->actingAs($this->admin);

    $this->get(StatePtLwf::getUrl())->assertOk()->assertSee('Odisha')->assertSee('Ended 1 Apr 2026')->assertSee('Professional tax – Karnataka v1');

    Livewire::test(StatePtLwf::class)
        ->assertActionVisible(TestAction::make('change')->table('OD'))
        ->callAction(TestAction::make('change')->table('OD'), ['pt' => true, 'lwf' => true, 'effective_from' => '2027-04-01', 'reason' => 'Odisha professional tax re-enacted'])
        ->assertHasNoActionErrors();
    expect(app(StateLevies::class)->pt('OD', '2027-04-01'))->toBeFalse()   // waits for a second administrator
        ->and(StateLevyChange::query()->count())->toBe(1);   // LWF was already charged: only PT recorded

    // The person who recorded it sees no Verify; a second platform administrator verifies it on the row.
    Livewire::test(StatePtLwf::class)->assertActionHidden(TestAction::make('verifyChange')->table('OD'));
    $this->actingAs($this->reviewer);
    Livewire::test(StatePtLwf::class)
        ->assertActionVisible(TestAction::make('verifyChange')->table('OD'))
        ->callAction(TestAction::make('verifyChange')->table('OD'), ['notes' => 'Checked the Repeal Act'])
        ->assertHasNoActionErrors();
    app(StateLevies::class)->forget();
    expect(app(StateLevies::class)->pt('OD', '2027-04-01'))->toBeTrue();

    $tenant = provisionTenant();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['compliance.view']));
    Livewire::test(StatePtLwf::class)->assertActionHidden(TestAction::make('change')->table('OD'));
    $this->actingAs(tenantUser($tenant, ['leave.view']))->get(StatePtLwf::getUrl())->assertForbidden();
});

it('publishes a law change from the Compliance rules page through the wizard, filled with the values in force', function () {
    Filament::getPanel('admin')->boot();
    $this->actingAs($this->admin);

    Livewire::test(ListComplianceRules::class)
        ->assertActionVisible('addStateRule')
        ->mountAction(TestAction::make('lawChange')->table($this->esi))
        ->assertSchemaStateSet(['name' => $this->esi->name, 'params.employee_rate' => 0.75, 'params.wage_ceiling' => 21000], 'mountedActionSchema0')
        ->fillForm(['effective_from' => '2027-04-01', 'reason' => 'ESIC notification: ceiling ₹25,000', 'timing' => 'now', 'params.wage_ceiling' => 25000])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $v2 = ComplianceRule::query()->where('code', 'ESI')->where('version', $this->v + 1)->sole();
    expect($v2->param('wage_ceiling'))->toBe(25000)->and($v2->param('employee_rate'))->toBe(0.0075)
        ->and($v2->param('contribution_periods'))->toBe([[4, 9], [10, 3]])->and($v2->effective_from->toDateString())->toBe('2027-04-01');

    $tenant = provisionTenant();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['compliance.view']));
    Livewire::test(ListComplianceRules::class)->assertActionHidden('addStateRule')->assertActionHidden(TestAction::make('lawChange')->table($this->esi));
});
