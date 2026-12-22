<?php

use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Letters\Services\LetterContext;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\SalaryProposalPreview;
use App\Domain\Payroll\Services\StructureFormulas;
use App\Filament\Pages\SalaryStructureBuilder;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PayrollTestHelpers.php';

/*
| Owner, 2026-12-20: "everything would be part of ctc" — from April 2026 (owner, 2026-12-22; it was December 2026) all the
| company pays by law is part of the CTC,
| never over it: employer PF, the PF administration and EDLI charges, employer ESI and a twelfth of the year's labour welfare
| fund. It comes off the balancing component, whether the component's formula names it or not; the fund's own lines are still
| posted in its own months, and months before April 2026 stay as they were.
*/

beforeEach(function () {
    $this->travelTo('2026-12-20 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->company = payrollCompany();
    $this->formulas = app(StructureFormulas::class);
    $this->line = fn (string $code, int $sort, ?string $override = null) => ['component' => SalaryComponent::query()->where('code', $code)->firstOrFail(), 'formula_override' => $override, 'sort_order' => $sort];
    // The Standard structure (BASIC 40% of CTC, HRA 50% of basic, CONV fixed, SPECIAL the rest), SPECIAL as given.
    $this->lines = fn (?string $special = null) => [($this->line)('BASIC', 10), ($this->line)('HRA', 20), ($this->line)('CONV', 30), ($this->line)('SPECIAL', 40, $special)];
    $this->preview = fn (?string $state, array $inputs = [], ?string $special = null, float $ctc = 600000) => $this->formulas->preview(($this->lines)($special), [],
        $inputs + ['ctc_annual' => $ctc, 'values' => ['CONV' => 1600], 'days' => 30, 'on' => '2026-12-31', 'lwf_state' => $state]);
    $this->paidByLaw = fn (array $totals): float => $totals['pf_employer'] + $totals['pf_charges'] + $totals['esi_employer'] + $totals['lwf_employer'];
    $this->calc = fn ($employee, int $year, int $month) => app(PayrollCalculator::class)->calculate($employee->refresh(), PayrollPeriod::for($this->company, $year, $month));
});

it('takes the PF charges and employer ESI out of the CTC, so pay and what the company pays by law come to the CTC', function () {
    // 50,000 a month, above the ESI ceiling: 46,949 pay + 2,817 PF (12% of half of it) + twice 117 of charges.
    expect(($this->preview)(null)['totals'])->toMatchArray(['employer_in_ctc' => true, 'esi_covered' => false, 'esi_employer' => 0.0, 'pf_employer' => 2817.0, 'pf_charges' => 234.0,
        'gross' => 46949.0, 'breakup' => 50000.0, 'difference' => 0.0]);

    // 21,000 a month, covered by ESI: its 3.25% comes out too.
    $preview = ($this->preview)('MH', [], null, 252000);
    $t = $preview['totals'];
    $engine = app(StatutoryEngine::class);
    expect($t['esi_covered'])->toBeTrue()->and($t['esi_in_ctc'])->toBeTrue()->and($t['esi_employer'])->toBeGreaterThan(0.0)->toBe($engine->esiOn($t['esi_eligibility_wages'], $t['esi_wages'], '2026-12-31')['employer'])
        ->and($t['pf_charges'])->toBeGreaterThan(0.0)->toBe($engine->pfChargesOn($t['pf_wages'], '2026-12-31', true))
        ->and($t['gross'] + ($this->paidByLaw)($t))->toBe(21000.0)->and($t['breakup'])->toBe(21000.0)->and($t['difference'])->toBe(0.0)
        ->and(implode(' ', $preview['warnings']))->not->toContain('part of CTC')
        ->and(collect($preview['rows'])->firstWhere('code', 'SPECIAL')['note'])->toContain('PF administration and EDLI charges', 'ESI', 'labour welfare fund 13.00');
});

it('gives the same pay whether the balancing formula names employer PF and ESI or not', function (float $ctc, bool $gratuity) {
    $pay = fn (string $formula) => collect(($this->preview)('KA', ['gratuity_in_ctc' => $gratuity], $formula, $ctc)['rows'])->pluck('monthly', 'code')->all();
    $named = $pay('max(0, ctc_monthly - basic - hra - conv - pf_employer - esi_employer)');

    expect($pay('max(0, ctc_monthly - basic - hra - conv - pf_employer)'))->toBe($named)
        ->and($pay('max(0, ctc_monthly - basic - hra - conv)'))->toBe($named)
        ->and($pay('max(0, gross_monthly - basic - hra - conv)'))->toBe($named);
})->with([
    'covered by ESI' => [252000, false],
    'covered by ESI, gratuity inside' => [252000, true],
    'near the ESI ceiling' => [540000, false],
    'above it, gratuity inside' => [600000, true],
    'PF at the ceiling' => [2400000, false],
]);

it('gives nothing up for a scheme that does not apply to the company or the employee', function () {
    payrollCompany(['pf_applicable' => false, 'esi_applicable' => false, 'lwf_applicable' => false]);
    $employee = salariedEmployee(252000);
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    expect(app(SalaryProposalPreview::class)->figures($employee, $segment)['preview']['totals'])->toMatchArray(['pf_employer' => 0.0, 'pf_charges' => 0.0, 'esi_employer' => 0.0, 'lwf_employer' => 0.0, 'gross' => 21000.0])
        ->and(($this->calc)($employee, 2026, 12)->gross())->toBe(21000.0);

    // The company has PF: somebody outside it still gives nothing up, the others do.
    payrollCompany(['pf_applicable' => true, 'esi_applicable' => false, 'lwf_applicable' => false]);
    $employee->statutoryDetail()->updateOrCreate([], ['pf_applicable' => false]);
    $outside = ($this->calc)($employee, 2026, 12);
    $employee->statutoryDetail()->updateOrCreate([], ['pf_applicable' => true]);
    $inside = ($this->calc)($employee, 2026, 12);
    expect($outside->gross())->toBe(21000.0)
        ->and($inside->gross())->toBeLessThan(21000.0)->and($inside->gross() + $inside->amount('PF_ER') + $inside->amount('PF_ADMIN'))->toBe(21000.0);
});

it('leaves months before April 2026 with the PF charges and ESI on top of the CTC', function () {
    $employee = salariedEmployee(252000);
    $march = ($this->calc)($employee, 2026, 3);
    $april = ($this->calc)($employee, 2026, 4);
    $paidByLaw = fn ($month) => $month->amount('PF_ER') + $month->amount('PF_ADMIN') + $month->amount('ESI_ER');

    expect($march->gross() + $march->amount('PF_ER'))->toBe(21000.0)->and($march->amount('PF_ADMIN'))->toBeGreaterThan(0.0)->and($march->amount('ESI_ER'))->toBeGreaterThan(0.0)
        ->and(($this->preview)('KA', ['on' => '2026-03-31'], null, 252000)['totals'])->toMatchArray(['employer_in_ctc' => false, 'esi_in_ctc' => false, 'gross' => $march->gross()])
        // Karnataka's fund: 9 a month set aside, from April 2026.
        ->and($april->gross() + $paidByLaw($april) + 9.0)->toBe(21000.0)
        ->and(StatutoryEngine::EMPLOYER_IN_CTC_FROM)->toBe('2026-04-01');
});

it('sets a twelfth of the company\'s yearly welfare fund aside from the balancing component, and the breakup still comes to the CTC', function (string $state, float $month, float $year) {
    // Without PF and ESI, whose own shares would follow the lower pay.
    $without = ($this->preview)(null, ['pf_applies' => false, 'esi_applies' => false]);
    $with = ($this->preview)($state, ['pf_applies' => false, 'esi_applies' => false]);
    $special = fn (array $preview) => (float) collect($preview['rows'])->firstWhere('code', 'SPECIAL')['monthly'];

    expect($with['totals'])->toMatchArray(['lwf_employer' => $month, 'lwf_employer_year' => $year, 'lwf_state' => $state])
        ->and($special($with))->toBe($special($without) - $month)
        ->and($with['totals']['gross'])->toBe($without['totals']['gross'] - $month)
        ->and($with['totals']['breakup'])->toBe($without['totals']['breakup'])->and($with['totals']['breakup'])->toBe(50000.0)
        ->and(implode(' ', $with['warnings']))->not->toContain('part of CTC')
        ->and($without['totals'])->toMatchArray(['lwf_employer' => 0.0, 'lwf_employer_year' => 0.0, 'lwf_state' => null]);
})->with([
    'twice a year (Maharashtra)' => ['MH', 13.0, 150.0],
    'once a year (Karnataka)' => ['KA', 9.0, 100.0],
    'less than a rupee a month (Delhi)' => ['DL', 1.0, 4.5],
    'every month, on the pay (Haryana)' => ['HR', 70.0, 840.0],
]);

it('sets nothing aside for the fund where the state has no fund, and nothing before April 2026', function () {
    expect(($this->preview)('UP')['totals']['lwf_employer'])->toBe(0.0)
        ->and(($this->preview)('MH', ['on' => '2026-03-31'])['totals']['lwf_employer'])->toBe(0.0)
        ->and(($this->preview)('MH', ['on' => StatutoryEngine::EMPLOYER_IN_CTC_FROM])['totals']['lwf_employer'])->toBe(13.0);
});

it('takes each amount once, whether the balance works from ctc_monthly, gross_monthly or with gratuity and ESI inside the CTC', function (string $formula, bool $gratuity, float $ctc) {
    $totals = ($this->preview)('MH', ['gratuity_in_ctc' => $gratuity], $formula, $ctc)['totals'];

    expect($totals['lwf_employer'])->toBe(13.0)->and(abs($totals['difference']))->toBeLessThan(1.0)
        ->and(round($totals['gross'] + ($this->paidByLaw)($totals) + ($gratuity ? $totals['gratuity'] : 0), 2))->toBe($totals['breakup']);
})->with([
    'ctc_monthly' => ['max(0, ctc_monthly - basic - hra - conv - pf_employer)', false, 600000],
    'gross_monthly' => ['max(0, gross_monthly - basic - hra - conv)', false, 600000],
    'gross_monthly with gratuity' => ['max(0, gross_monthly - basic - hra - conv)', true, 600000],
    'gratuity named in the formula' => ['max(0, ctc_monthly - basic - hra - conv - pf_employer - gratuity_ctc)', true, 600000],
    'employer ESI inside' => ['max(0, ctc_monthly - basic - hra - conv - pf_employer - esi_employer)', true, 252000],
]);

// 2026-12-21: basic, the first line, was worked out before PF had come off, and nothing worked it out again.
it('works basic out on gross_monthly once all of it has come off, on the payslip too', function (bool $gratuity, float $basic, float $gross) {
    $formulas = ['BASIC' => 'gross_monthly * 0.5', 'SPECIAL' => 'max(0, ctc_monthly - basic - hra - conv - pf_employer)'];
    $preview = $this->formulas->preview([($this->line)('BASIC', 10, $formulas['BASIC']), ($this->line)('HRA', 20), ($this->line)('CONV', 30), ($this->line)('SPECIAL', 40, $formulas['SPECIAL'])], [],
        ['ctc_annual' => 1200000, 'values' => ['CONV' => 1600], 'on' => '2026-12-31', 'gratuity_in_ctc' => $gratuity]);
    // 1,00,000 a month less PF of 3,000 and its charges of 250, and with the gratuity inside 4.81% of half of what is left.
    expect($preview['totals'])->toMatchArray(['gross' => $gross, 'gross_monthly' => $gross, 'pf_employer' => 3000.0, 'pf_charges' => 250.0, 'breakup' => 100000.0])
        ->and(collect($preview['rows'])->firstWhere('code', 'BASIC')['monthly'])->toBe($basic);

    payrollCompany(['gratuity_in_ctc' => $gratuity, 'lwf_applicable' => false]);
    $employee = salariedEmployee(1200000);
    $structures = app(CompensationStructures::class);
    $draft = $structures->newVersion(SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail(), $this->admin, '2026-12-01');
    $structures->updateDraft($draft, ['components' => $draft->components()->with('component')->get()
        ->map(fn ($c) => ['formula_override' => $formulas[$c->component->code] ?? $c->formula_override] + $c->only(['salary_component_id', 'pay_nature', 'frequency', 'sort_order']))->all()], $this->admin);
    $structures->approve($structures->submit($draft, $this->admin), tenantUser($this->tenant, ['compensation.approve']));
    expect(($this->calc)($employee, 2026, 12)->amount('BASIC'))->toBe($basic);
})->with(['gratuity over the CTC' => [false, 48375.0, 96750.0], 'gratuity inside it' => [true, 47240.0, 94479.0]]);

it('takes it off the only component of a structure that has just one', function (string $formula) {
    $totals = fn (bool $pf) => $this->formulas->preview([($this->line)('BASIC', 10, $formula)], [], ['ctc_annual' => 600000, 'on' => '2026-12-31', 'lwf_state' => 'MH', 'pf_applies' => $pf, 'esi_applies' => false])['totals'];

    expect($totals(false))->toMatchArray(['gross' => 49987.0, 'lwf_employer' => 13.0, 'breakup' => 50000.0])
        // 12% and twice 0.5% of the first 25,000.
        ->and($totals(true))->toMatchArray(['gross' => 46737.0, 'pf_employer' => 3000.0, 'pf_charges' => 250.0, 'lwf_employer' => 13.0, 'breakup' => 50000.0]);
})->with(['ctc_monthly', 'max(0, ctc_monthly - pf_employer)', 'gross_monthly']);

it('says so when no component takes what is left of the CTC, and adds it to a CTC built from amounts', function () {
    $lines = [($this->line)('BASIC', 10, 'ctc_monthly * 0.6'), ($this->line)('HRA', 20, 'ctc_monthly * 0.4')];
    $warnings = fn (array $inputs) => implode(' ', $this->formulas->preview($lines, [], $inputs + ['ctc_annual' => 600000, 'on' => '2026-12-31', 'pf_applies' => false, 'esi_applies' => false])['warnings']);
    expect($warnings(['lwf_state' => 'MH']))->toContain('is part of CTC, but the structure has no balancing component')
        ->and($warnings(['pf_applies' => true]))->toContain('is part of CTC, but the structure has no balancing component')
        ->and($warnings([]))->not->toContain('no balancing component');

    $amounts = [($this->line)('CONV', 10)];
    $ctc = fn (string $on, array $statutory) => $this->formulas->componentsCtc($amounts, [], ['CONV' => 20000], [], now()->parse($on), $statutory + ['pf_applies' => false, 'esi_applies' => false]);
    expect($ctc('2026-12-31', []))->toBe(240000.0)
        ->and($ctc('2026-12-31', ['lwf_state' => 'MH']))->toBe(240156.0)
        // PF on half of the pay: 1,200 and twice 50 a month; before April 2026 only the 1,200 was counted.
        ->and($ctc('2026-12-31', ['pf_applies' => true]))->toBe(240000.0 + 1300 * 12)
        ->and($ctc('2026-03-31', ['pf_applies' => true]))->toBe(240000.0 + 1200 * 12)
        ->and($ctc('2026-12-31', ['esi_applies' => true]))->toBeGreaterThan(240000.0)
        ->and($ctc('2026-03-31', ['esi_applies' => true]))->toBe(240000.0);
});

it('pays what the breakup shows, posts the fund in its own months, and leaves months before April 2026 as they were', function () {
    $this->company = payrollCompany(['pt_state' => 'MH', 'lwf_state' => 'MH']);
    $employee = salariedEmployee(600000);
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $special = (float) collect(app(SalaryProposalPreview::class)->figures($employee, $segment)['preview']['rows'])->firstWhere('code', 'SPECIAL')['monthly'];
    $march = ($this->calc)($employee, 2026, 3);
    $december = ($this->calc)($employee, 2026, 12);
    $january = ($this->calc)($employee, 2027, 1);

    // 13 for the fund and 234 of PF charges less, and 14 back because PF follows the lower pay.
    expect($december->amount('SPECIAL'))->toBe($special)->toBe(15337.0)->and($january->amount('SPECIAL'))->toBe($special)
        // March: PF on the 15,000 wage ceiling of the time (1,800), nothing else off.
        ->and($march->amount('SPECIAL'))->toBe(16600.0)
        ->and($december->amount('LWF_ER'))->toBe(75.0)->and($december->amount('LWF_EE'))->toBe(25.0)->and($january->amount('LWF_ER'))->toBe(0.0)
        ->and($december->amount('PF_ER'))->toBe(2816.0)->and($december->amount('PF_ADMIN'))->toBe(234.0)
        ->and($december->inputs['segments'][0]['employer_in_ctc'])->toEqual(['pf_employer' => 2816.0, 'pf_charges' => 234.0, 'lwf_employer' => 13.0, 'lwf_employer_year' => 150.0, 'lwf_state' => 'MH'])
        ->and($march->inputs['segments'][0])->not->toHaveKey('employer_in_ctc');

    // Somebody outside the fund gives nothing up for it.
    $employee->statutoryDetail()->updateOrCreate([], ['lwf_applicable' => false]);
    expect(($this->calc)($employee, 2026, 12)->amount('SPECIAL'))->toBe(15349.0)
        ->and(StructureFormulas::statutoryInputs($employee->refresh(), today()))->toMatchArray(['pf_applies' => true, 'lwf_state' => null]);
});

it('lists it all under the employer contributions in the CTC, never over it, on the salary card and in the letter', function () {
    payrollCompany(['pt_state' => 'HR', 'lwf_state' => 'HR']);
    $employee = salariedEmployee(600000);
    $revisions = app(SalaryRevisions::class);
    $segment = $revisions->inForce($employee, today());
    $pay = $revisions->breakup($segment, $revisions->figures($employee, $segment));

    expect($pay['employer']['LWF_ER'])->toBe(['name' => 'Labour welfare fund (employer)', 'amount' => 70.0])
        ->and(array_keys($pay['employer']))->toContain('PF_ER', 'PF_ADMIN', 'LWF_ER')
        ->and(array_keys($pay['employer_over']))->toBe(['GRATUITY'])
        ->and(round($pay['gross'] + $pay['employer_total'], 2))->toBe($pay['ctc_monthly']);

    $annexure = collect(app(LetterContext::class)->salaryFor($employee, $segment, today())['annexure']->toArray());
    expect($annexure->firstWhere('label', 'Employer labour welfare fund')['monthly'])->toEqual(70)
        ->and($annexure->firstWhere('label', 'PF administration and EDLI charges')['monthly'])->toEqual($pay['employer']['PF_ADMIN']['amount'])
        ->and($annexure->firstWhere('label', 'Gross salary')['monthly'])->toEqual($pay['gross']);

    // Covered by ESI: that is in the CTC too.
    $worker = salariedEmployee(252000);
    $segment = $revisions->inForce($worker, today());
    $pay = $revisions->breakup($segment, $revisions->figures($worker, $segment));
    expect($pay['employer'])->toHaveKey('ESI_ER')->and(array_keys($pay['employer_over']))->toBe(['GRATUITY'])
        ->and(round($pay['gross'] + $pay['employer_total'], 2))->toBe(21000.0)
        ->and(collect(app(LetterContext::class)->salaryFor($worker, $segment, today())['annexure']->toArray())->firstWhere('label', 'Employer ESI')['monthly'])->toEqual($pay['employer']['ESI_ER']['amount']);
});

it('adds up to the CTC everywhere when a rupee\'s rounding flips an amount, and the payslip never goes over it', function () {
    payrollCompany(['pt_state' => 'MH', 'lwf_state' => 'MH']);
    $employee = salariedEmployee(252000);
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $figures = app(SalaryRevisions::class)->figures($employee, $segment);
    $pay = app(SalaryRevisions::class)->breakup($segment, $figures);
    $december = ($this->calc)($employee, 2026, 12);

    // 19,408 pay: 12% of half of it is 1,164.48, but a rupee more pay asks for 1,164.54, a rupee more PF. So 1,165 is set aside.
    expect($figures['preview']['totals'])->toMatchArray(['gross' => 19408.0, 'pf_employer' => 1165.0, 'pf_charges' => 98.0, 'esi_employer' => 316.0, 'lwf_employer' => 13.0])
        ->and($pay['employer']['PF_ER']['amount'])->toBe(1165.0)->and(round($pay['gross'] + $pay['employer_total'], 2))->toBe(21000.0)
        ->and($december->gross())->toBe(19408.0)->and($december->amount('PF_ER'))->toBe(1164.0);
});

it('shows it all in the structure builder, with the welfare fund of the state chosen', function () {
    Filament::getPanel('admin')->boot();
    $structure = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();

    // The sample starts in the company's own state (Karnataka).
    Livewire::withQueryParams(['structure' => $structure->id])->test(SalaryStructureBuilder::class)->assertOk()->assertSet('data.sample_lwf_state', 'KA')
        ->call('goTo', 3)->assertSee('PF administration and insurance (EDLI)')->assertSee('Employer ESI')->assertSee('Employer labour welfare fund')->assertSee('100 a year, set aside monthly')
        ->set('data.sample_lwf_state', null)->assertDontSee('Employer labour welfare fund')
        ->set('data.sample_pf', false)->assertDontSee('PF administration and insurance (EDLI)');
});
