<?php

use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Website\Models\WebsiteRevision;
use App\Domain\Website\Services\Website;
use App\Domain\Website\Support\CalculatorRules;
use App\Domain\Website\Support\MinimumWages;
use App\Domain\Website\Support\SiteContent;
use App\Domain\Website\Support\SiteDefaults;
use App\Filament\Pages\PlatformWebsitePage;
use App\Filament\Support\Compliance\RuleParameterFields;
use App\Filament\Support\Website\WebsiteForms;
use App\Support\Tenancy\TenantContext;
use Livewire\Livewire;

/*
| Owner, 2026-11-29: "add an income tax calculator and a PF calculator as per latest compliance, add it to the CMS so the
| admin can make changes" — then "statutory bonus calculator as well, as per latest compliance, state-wise minimum wage".
| The three read the rule version in force on Compliance rules (TDS, EPF, BONUS) unless the block sets its own figures;
| the bonus calculator offers each state's minimum wage; a site saved before them gets the pages from the library.
*/

beforeEach(function () {
    $this->operator = platformAdmin();
    $this->website = app(Website::class);
    app(TenantContext::class)->bypass(fn () => app(ComplianceRules::class)->sync());
    CalculatorRules::forget();
});

function liveCalculators(?callable $change = null): void
{
    $website = app(Website::class);
    $website->saveArea('site', ['enabled' => true], test()->operator);
    if ($change !== null) {
        $change($website, test()->operator);
    }
    $website->publish(test()->operator, 'Test publish');
}

/** The default page for a tool, with its calculator block's data changed. */
function toolPage(string $slug, array $data): array
{
    $page = (new SiteContent(SiteDefaults::content()))->page("tools/{$slug}", true);
    $page['blocks'][0]['data'] = $data + $page['blocks'][0]['data'];

    return $page;
}

it('serves the income tax, PF and bonus calculators on the rule versions in force', function () {
    liveCalculators();

    $tax = $this->get('/tools/income-tax-calculator')->assertOk()
        ->assertSee('data-ps-calc="income_tax"', false)->assertSee('data-figures="rules"', false)->assertSee('data-tax-year="2026-27"', false)
        ->assertSee('data-field="salary"', false)->assertSee('data-field="age"', false)->assertSee('data-field="c80"', false)->assertSee('data-field="home_loan"', false)
        ->assertSee('Only the old regime allows these')->assertSee('Up to ₹1,50,000')->assertSee('Up to ₹2,00,000')
        ->assertSee('Bengaluru, Hyderabad, Pune or Ahmedabad')
        ->assertSee('for tax year 2026-27 under the Income-tax Act, 2025')
        ->assertSee('nil up to ₹4 lakh, 5% to ₹8 lakh, 10% to ₹12 lakh')
        ->getContent();
    expect($tax)->toContain('data-rules="'.e(json_encode(CalculatorRules::figures('income_tax')['params'])).'"');

    $this->get('/tools/pf-calculator')->assertOk()
        ->assertSee('data-ps-calc="pf"', false)->assertSee('data-field="eps_member"', false)->assertSee('value="8.25"', false)
        ->assertSee('The employer restricts PF to the ₹25,000 wage ceiling')
        ->assertSee('the EPFO wage ceiling from 17 September 2026')
        ->assertSee('8.33% of wages up to ₹25,000 goes to the pension scheme (EPS) until the member is 58');

    $this->get('/tools/bonus-calculator')->assertOk()
        ->assertSee('data-ps-calc="bonus"', false)->assertSee('data-field="mw_state" data-ps-picker', false)->assertSee('data-field="minimum_wage"', false)
        ->assertSee('data-name="Central sphere, area A (large cities)"', false)->assertSee('data-name="Maharashtra"', false)
        ->assertSee('whose wages are ₹21,000 a month or less')
        ->assertSee('wages of at most ₹7,000 a month, or the minimum wage for the employment if that is higher')
        ->assertSee('data-wages="'.e(json_encode(MinimumWages::table())).'"', false);

    $this->get('/tools')->assertOk()->assertSee('Income tax calculator')->assertSee('PF calculator')->assertSee('Statutory bonus calculator');
    $this->get('/')->assertOk()->assertSee('href="/tools/income-tax-calculator"', false)->assertSee('href="/tools/bonus-calculator"', false);
});

it('reads each figure from Compliance rules: TDS v5, EPF v4 and BONUS v2, with the website-only figures marked', function () {
    $tax = CalculatorRules::figures('income_tax');
    $pf = CalculatorRules::figures('pf');
    $bonus = CalculatorRules::figures('bonus');

    expect($tax['rule'])->toMatchArray(['code' => 'TDS', 'version' => 5, 'from' => '1 April 2026'])
        ->and($tax['params']['new'])->toMatchArray(['standard_deduction' => 75000, 'rebate_income_limit' => 1200000, 'rebate_max' => 60000])
        ->and($tax['params']['old']['slabs_senior'][0])->toEqual([300000, 0])
        ->and($tax['params']['old']['house_property_interest_limit'])->toBe(200000)
        // TDS v5 (2026-12-16 closure) holds the home-loan interest limit; only the government employer's NPS rate is the page's.
        ->and($tax['website_only'])->toBe(['government_nps_rate'])
        ->and($tax['params'])->not->toHaveKeys(['legal_basis', 'deduction_trigger'])
        ->and($pf['rule'])->toMatchArray(['code' => 'EPF', 'version' => 4])
        ->and($pf['params'])->toMatchArray(['wage_ceiling' => 25000, 'eps_wage_ceiling' => 25000, 'eps_rate' => 0.0833, 'round' => 'nearest'])
        ->and($bonus['rule'])->toMatchArray(['code' => 'BONUS', 'version' => 2])
        ->and($bonus['params'])->toMatchArray(['eligibility_ceiling' => 21000, 'calculation_ceiling' => 7000, 'calculation_ceiling_rule' => 'max_with_minimum_wage']);
});

it('uses figures set on the page instead of the rules, and writes the seeded note from them', function () {
    $custom = CalculatorRules::editable('income_tax');
    $custom['new']['standard_deduction'] = 100000;
    $custom['new']['slabs'] = [[500000, 0], [null, 0.2]];
    $custom['cess_rate'] = 0.05;
    liveCalculators(fn (Website $website, $operator) => $website->savePage('tools/income-tax-calculator', toolPage('income-tax-calculator', ['figures' => 'page', 'custom' => $custom]), $operator));

    $html = $this->get('/tools/income-tax-calculator')->assertOk()
        ->assertSee('data-figures="page"', false)
        ->assertSee('New regime (the default): nil up to ₹5 lakh, 20% above ₹5 lakh; a standard deduction of ₹1 lakh')
        ->assertSee('health and education cess 5%')
        ->getContent();
    preg_match('/data-rules="([^"]+)"/', $html, $m);
    $rules = json_decode(html_entity_decode($m[1]), true);
    expect($rules['new']['standard_deduction'])->toBe(100000)->and($rules['cess_rate'])->toBe(0.05)
        // What the page leaves alone stays the rule's.
        ->and($rules['old']['standard_deduction'])->toBe(50000);

    // Back to the rules: the page figures stay stored, the page follows Compliance rules again.
    liveCalculators(fn (Website $website, $operator) => $website->savePage('tools/income-tax-calculator', toolPage('income-tax-calculator', ['figures' => 'rules', 'custom' => $custom]), $operator));
    $this->get('/tools/income-tax-calculator')->assertOk()->assertSee('data-figures="rules"', false)->assertSee('a standard deduction of ₹75,000');

    // A note the administrator rewrote is shown as written.
    liveCalculators(fn (Website $website, $operator) => $website->savePage('tools/pf-calculator', toolPage('pf-calculator', ['note' => 'Ask our payroll desk about your own PF.']), $operator));
    $this->get('/tools/pf-calculator')->assertOk()->assertSee('Ask our payroll desk about your own PF.')->assertDontSee('goes to the pension scheme (EPS)');
});

it('round-trips a calculator\'s own figures through the page form in the shape of its rule', function () {
    $template = CalculatorRules::editable('pf');
    $page = toolPage('pf-calculator', ['figures' => 'page', 'custom' => ['wage_ceiling' => 30000] + $template]);

    $form = WebsiteForms::fillPage($page);
    $state = $form['blocks'][0]['data']['custom_pf'];
    expect($state['employee_rate'])->toEqual(12)->and($state['wage_ceiling'])->toEqual(30000);

    $state['employee_rate'] = '10';
    $form['blocks'][0]['data']['custom_pf'] = $state;
    $stored = WebsiteForms::storePage($form)['blocks'][0]['data'];
    expect($stored)->not->toHaveKey('custom_pf')
        ->and($stored['custom'])->toMatchArray(['employee_rate' => 0.10, 'wage_ceiling' => 30000, 'eps_rate' => 0.0833, 'round' => 'nearest'])
        ->and(RuleParameterFields::payload('EPF', RuleParameterFields::fill('EPF', $template), $template))->toEqual($template);
});

it('lets an operator set the figures on the page from the editor', function () {
    $this->actingAs($this->operator);
    $state = RuleParameterFields::fill('BONUS', CalculatorRules::editable('bonus'));
    $state['calculation_ceiling'] = 9000;
    $page = WebsiteForms::fillPage(toolPage('bonus-calculator', []));
    $page['blocks'][0]['data'] = ['figures' => 'page', 'custom_bonus' => $state] + $page['blocks'][0]['data'];

    Livewire::test(PlatformWebsitePage::class)->set('area', 'pages')
        ->callAction('editPage', ['blocks' => $page['blocks']], ['slug' => 'tools/bonus-calculator'])
        ->assertHasNoActionErrors();

    $block = $this->website->draft()->page('tools/bonus-calculator', true)['blocks'][0]['data'];
    expect($block['figures'])->toBe('page')->and($block['custom']['calculation_ceiling'])->toEqual(9000)
        ->and(CalculatorRules::forBlock('bonus', $block)['params']['calculation_ceiling'])->toEqual(9000);
});

it('offers each state\'s minimum wage, or a table set on the page', function () {
    $table = MinimumWages::table();
    expect(array_slice(array_keys($table), 0, 4))->toBe(['CENTRAL_A', 'CENTRAL_B', 'CENTRAL_C', 'AN'])
        ->and(array_keys($table['MH']))->toBe(['name', 'unskilled', 'semi_skilled', 'skilled', 'highly_skilled', 'from', 'category', 'source', 'basis'])
        // Research 2026-11-29: Maharashtra shops Zone I July–December 2026; Central area A from the 1 Oct 2026 VDA order.
        ->and($table['MH'])->toMatchArray(['unskilled' => 14155, 'skilled' => 15766, 'highly_skilled' => null, 'from' => '2026-07-01', 'basis' => 'official'])
        ->and($table['CENTRAL_A'])->toMatchArray(['unskilled' => 21840, 'highly_skilled' => 28886, 'from' => '2026-10-01'])
        ->and($table['LD'])->toMatchArray(['unskilled' => null, 'skilled' => null, 'from' => null])
        // Every figure held has a date and a source.
        ->and(collect($table)->filter(fn ($r) => $r['unskilled'] !== null)->every(fn ($r) => $r['from'] !== null && str_starts_with((string) $r['source'], 'https://')))->toBeTrue();

    $own = MinimumWages::forBlock(['wages' => 'page', 'minimum_wages' => [
        ['state' => 'KA', 'unskilled' => '15000.4', 'semi_skilled' => '', 'skilled' => '17000', 'highly_skilled' => null, 'from' => '2026-10-01', 'category' => 'Shops', 'source' => 'https://example.gov.in/n.pdf'],
        ['state' => 'XX', 'unskilled' => '1'],
        ['state' => 'MH', 'unskilled' => '-5', 'from' => 'soon', 'source' => 'javascript:alert(1)'],
    ]]);
    expect(array_keys($own))->toBe(['KA', 'MH'])
        ->and($own['KA'])->toMatchArray(['name' => 'Karnataka', 'unskilled' => 15000.4, 'semi_skilled' => null, 'skilled' => 17000, 'from' => '2026-10-01', 'source' => 'https://example.gov.in/n.pdf'])
        ->and($own['MH'])->toMatchArray(['unskilled' => null, 'from' => null, 'source' => null])
        // The HumIQ table unless the block says otherwise.
        ->and(MinimumWages::forBlock(['wages' => 'humiq', 'minimum_wages' => [['state' => 'KA']]]))->toBe($table);
});

it('adds the new tools to a site saved before them, with their menu links and Free tools tiles', function () {
    // A site saved before 2026-11-29: no income tax, PF or bonus pages, links or tiles.
    $content = SiteDefaults::content();
    $new = SiteDefaults::NEW_IN_LIBRARY;
    $content['pages'] = array_values(array_filter($content['pages'], fn (array $p) => ! in_array($p['slug'], $new, true)));
    $strip = fn (array $items) => array_values(array_filter($items, fn ($i) => ! in_array(ltrim((string) ($i['url'] ?? ''), '/'), $new, true)));
    foreach ($content['header']['menus'] as $m => $menu) {
        foreach ($menu['columns'] ?? [] as $c => $column) {
            $content['header']['menus'][$m]['columns'][$c]['links'] = $strip($column['links']);
        }
    }
    foreach ($content['pages'] as $p => $page) {
        foreach ($page['blocks'] as $b => $block) {
            if ($block['type'] === 'features') {
                $content['pages'][$p]['blocks'][$b]['data']['items'] = $strip($block['data']['items']);
            }
        }
    }
    WebsiteRevision::query()->create(['status' => 'draft', 'content' => $content, 'created_by' => $this->operator->id, 'updated_by' => $this->operator->id]);

    expect(array_keys($this->website->libraryPages()))->toBe($new);

    $this->actingAs($this->operator);
    Livewire::test(PlatformWebsitePage::class)->set('area', 'pages')
        ->assertActionVisible('addFromLibrary')
        ->callAction('addFromLibrary', ['slugs' => $new, 'links' => true])
        ->assertHasNoActionErrors()
        ->assertActionHidden('addFromLibrary');

    $draft = $this->website->draft();
    $tools = collect($draft->menus())->firstWhere('label', 'Tools');
    $calculators = collect($tools['columns'])->firstWhere('heading', 'Calculators');
    $grid = collect($draft->page('tools')['blocks'])->first(fn ($b) => $b['type'] === 'features' && ($b['data']['heading'] ?? '') === 'Pay calculators');
    expect($draft->page('tools/income-tax-calculator', true))->not->toBeNull()
        ->and(collect($calculators['links'])->pluck('url')->all())->toContain('/tools/income-tax-calculator', '/tools/pf-calculator', '/tools/bonus-calculator')
        ->and(collect($grid['data']['items'])->pluck('url')->all())->toContain('/tools/bonus-calculator')
        ->and(fn () => $this->website->addLibraryPages($new, $this->operator))->toThrow(InvalidArgumentException::class);
});
