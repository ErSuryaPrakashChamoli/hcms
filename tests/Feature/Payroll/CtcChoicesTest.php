<?php

use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compensation\Services\StructureBuilder;
use App\Domain\Letters\Services\LetterContext;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\StructureFormulas;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\SalaryStructureBuilder;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PayrollTestHelpers.php';

/*
| Owner, 2026-12-21: a salary structure chooses whether the company's PF (with its administration and EDLI charges) and the
| statutory bonus are part of the CTC or over it, as the recruitment system's structures do, so the payslip matches the offer.
| Without a choice nothing changes: PF is part of the CTC and the bonus is over it. Owner, 2026-12-22: and the PF charges alone
| can be over it (pf_charges_in_ctc), the company's PF still in it.
*/

beforeEach(function () {
    $this->travelTo('2026-12-20 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->company = payrollCompany(['lwf_applicable' => false]);
    $this->formulas = app(StructureFormulas::class);
    $this->line = fn (string $code, int $sort, ?string $override = null) => ['component' => SalaryComponent::query()->where('code', $code)->firstOrFail(), 'formula_override' => $override, 'sort_order' => $sort];
    // The Standard structure (BASIC 40% of CTC, HRA 50% of basic, CONV fixed, SPECIAL the rest), BASIC and SPECIAL as given.
    $this->preview = fn (array $inputs = [], ?string $special = null, float $ctc = 600000, ?string $basic = null) => $this->formulas->preview(
        [($this->line)('BASIC', 10, $basic), ($this->line)('HRA', 20), ($this->line)('CONV', 30), ($this->line)('SPECIAL', 40, $special)], [],
        $inputs + ['ctc_annual' => $ctc, 'values' => ['CONV' => 1600], 'days' => 30, 'on' => '2026-12-31']);
    $this->calc = fn ($employee, int $year, int $month) => app(PayrollCalculator::class)->calculate($employee->refresh(), PayrollPeriod::for($this->company, $year, $month));
});

it('pays the whole CTC when the company PF is over it, whatever the balancing formula takes off', function (string $special) {
    // PF on half of 50,000, the wages under the Labour Codes: 12% is 3,000 and the charges are twice 125, over the CTC.
    expect(($this->preview)(['pf_in_ctc' => false], $special)['totals'])->toMatchArray(['gross' => 50000.0, 'gross_monthly' => 50000.0, 'pf_employer' => 3000.0, 'pf_charges' => 250.0,
        'pf_employee' => 3000.0, 'pf_in_ctc' => false, 'pf_over_ctc' => true, 'breakup' => 50000.0, 'difference' => 0.0]);
})->with([
    'PF named' => 'max(0, ctc_monthly - basic - hra - conv - pf_employer)',
    'PF not named' => 'max(0, ctc_monthly - basic - hra - conv)',
    'from gross pay' => 'max(0, gross_monthly - basic - hra - conv)',
]);

it('takes a twelfth of the year\'s bonus out of the CTC when it is part of it, whatever the balancing formula names', function (string $special) {
    // 8.33% of 7,000 is 583. PF then follows the lower pay: 12% and twice 0.5% of half of 46,401.
    expect(($this->preview)(['bonus_in_ctc' => true], $special)['totals'])->toMatchArray(['bonus_set_aside' => 583.0, 'gross' => 46401.0, 'pf_employer' => 2784.0, 'pf_charges' => 232.0, 'breakup' => 50000.0, 'difference' => 0.0]);
})->with([
    'PF named' => 'max(0, ctc_monthly - basic - hra - conv - pf_employer)',
    'nothing named' => 'max(0, ctc_monthly - basic - hra - conv)',
    'from gross pay' => 'max(0, gross_monthly - basic - hra - conv)',
]);

it('takes the bonus off gross_monthly before basic is worked out from it', function () {
    // Basic is half of what is left of 45,000 after the bonus, PF with its charges and ESI; before, half of all of it.
    $preview = ($this->preview)(['bonus_in_ctc' => true], 'max(0, gross_monthly - basic - hra - conv)', 540000, 'gross_monthly * 0.5');

    expect($preview['totals']['bonus_set_aside'])->toBe(583.0)->and($preview['totals']['difference'])->toBe(0.0)
        ->and(collect($preview['rows'])->firstWhere('code', 'BASIC')['monthly'])->toBe(round($preview['totals']['gross'] / 2));
});

it('sets the bonus aside as a bonus run will pay it', function () {
    $setAside = fn (string $basic) => ($this->preview)(['bonus_in_ctc' => true], null, 600000, $basic)['totals'];

    // On Basic and DA up to the limit; nothing above it, and the pay has it back.
    expect($setAside('21000')['bonus_set_aside'])->toBe(583.0)
        ->and($setAside('21001'))->toMatchArray(['bonus_set_aside' => 0.0, 'bonus_wages' => 21001.0, 'bonus_wage_ceiling' => 21000.0, 'gross' => ($this->preview)([], null, 600000, '21001')['totals']['gross']])
        ->and($setAside('6000')['bonus_set_aside'])->toBe(500.0);

    // At the percentage the company pays, and never less than the law's when the setting is one a run refuses.
    app(SettingsRepository::class)->set('payroll.bonus.percent', 10);
    expect($setAside('20000')['bonus_set_aside'])->toBe(700.0);
    app(SettingsRepository::class)->set('payroll.bonus.percent', 5);
    expect($setAside('20000')['bonus_set_aside'])->toBe(583.0);

    // Bonus the structure pays every month counts as paid, so only the rest is set aside.
    SalaryComponent::query()->where('code', 'CONV')->firstOrFail()->update(['classification' => 'bonus']);
    expect(($this->preview)(['bonus_in_ctc' => true, 'values' => ['CONV' => 400]])['totals']['bonus_set_aside'])->toBe(183.0)
        ->and(($this->preview)(['bonus_in_ctc' => true, 'values' => ['CONV' => 1600]])['totals']['bonus_set_aside'])->toBe(0.0);
});

it('adds to a CTC built from amounts only what is part of it', function () {
    $ctc = fn (array $choices) => $this->formulas->componentsCtc([($this->line)('BASIC', 10, 'conv * 2'), ($this->line)('CONV', 5)], [], ['CONV' => 8000], [], now(), $choices + ['esi_applies' => false]);

    // 24,000 of pay, PF on 16,000 of basic: 1,920 and twice 80. The bonus is 583.
    expect($ctc([]))->toBe((24000.0 + 2080) * 12)
        ->and($ctc(['pf_in_ctc' => false]))->toBe(24000.0 * 12)
        ->and($ctc(['bonus_in_ctc' => true]))->toBe((24000.0 + 2080 + 583) * 12);
});

it('pays by the choices of the structure version in force, and still pays the PF that is over the CTC', function () {
    $employee = salariedEmployee(600000);
    approveStructureVersion('STANDARD', '2026-12-01', [], ['pf_in_ctc' => false, 'bonus_in_ctc' => true]);
    $november = ($this->calc)($employee, 2026, 11);
    $december = ($this->calc)($employee, 2026, 12);

    // November is under the version before, all the company pays by law inside the CTC (from April 2026).
    expect($november->gross())->toBe(46949.0)->and($november->inputs['segments'][0])->not->toHaveKey('pf_over_ctc')
        ->and($november->inputs['segments'][0]['employer_in_ctc'])->toHaveKeys(['pf_employer', 'pf_charges']);
    // 50,000 less the 583 set aside; PF on half of it is due all the same, and no line pays the bonus.
    expect($december->gross())->toBe(49417.0)->and($december->amount('PF_ER'))->toBe(2965.0)->and($december->amount('PF_EE'))->toBe(2965.0)->and($december->amount('PF_ADMIN'))->toBe(248.0)
        ->and($december->amount('BONUS'))->toBe(0.0)
        ->and($december->inputs['segments'][0])->toMatchArray(['pf_over_ctc' => true, 'employer_in_ctc' => ['bonus_set_aside' => 583.0]])
        ->and(collect($december->inputs['rules_consulted'])->pluck('rule_code'))->toContain('BONUS')
        ->and(collect($november->inputs['rules_consulted'])->pluck('rule_code'))->not->toContain('BONUS');
});

it('keeps to the choices in a month before all the company pays became part of the CTC', function () {
    $march = fn (array $choices, ?string $special = null) => ($this->preview)($choices + ['on' => '2026-03-31'], $special)['totals'];

    expect($march(['pf_in_ctc' => false]))->toMatchArray(['gross' => 50000.0, 'breakup' => 50000.0])
        ->and($march(['pf_in_ctc' => false, 'bonus_in_ctc' => true]))->toMatchArray(['gross' => 49417.0, 'breakup' => 50000.0])
        // Its PF charges stay over the CTC, as in every month before April 2026.
        ->and($march(['bonus_in_ctc' => true]))->toMatchArray(['bonus_set_aside' => 583.0, 'employer_in_ctc' => false, 'pf_charges_in_ctc' => false, 'difference' => 0.0]);
});

it('lists them where they are on the salary card and in the letter, and both add up to the CTC', function () {
    $employee = salariedEmployee(600000);
    approveStructureVersion('STANDARD', '2026-12-01', [], ['pf_in_ctc' => false, 'bonus_in_ctc' => true]);
    $revisions = app(SalaryRevisions::class);
    $segment = $revisions->inForce($employee, today());
    $pay = $revisions->breakup($segment, $revisions->figures($employee, $segment));

    expect($pay['employer'])->toBe(['STATUTORY_BONUS' => ['name' => 'Statutory bonus (paid once a year)', 'amount' => 583.0]])
        ->and(array_keys($pay['employer_over']))->toBe(['PF_ER', 'PF_ADMIN', 'GRATUITY'])
        ->and($pay['gross'] + $pay['employer_total'])->toBe($pay['ctc_monthly'])->toBe(50000.0);

    $annexure = collect(app(LetterContext::class)->salaryFor($employee, $segment, today())['annexure']->toArray());
    expect($annexure->pluck('label')->all())->toContain('Statutory bonus (paid once a year)')->not->toContain('Employer PF', 'PF administration and EDLI charges')
        ->and($annexure->firstWhere('label', 'Gross salary')['monthly'])->toEqual(49417)
        ->and($annexure->firstWhere('label', 'Total employer contributions')['monthly'])->toEqual(583);
});

it('is chosen in the structure builder, read back before saving, and noted for the approver', function () {
    Filament::getPanel('admin')->boot();
    $standard = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();

    // A structure from before the choice opens as it is paid, and is saved so when nobody answers.
    $page = Livewire::test(SalaryStructureBuilder::class, ['structureId' => $standard->id])->assertOk()->assertSet('data.pf_in_ctc', 1)->assertSet('data.bonus_in_ctc', 0)
        ->call('goTo', 3)->assertSee('Employer PF')->assertDontSee('Over the CTC')->assertDontSee('Set aside monthly, paid once a year')
        ->call('goTo', 1)->set('data.pf_in_ctc', '0')->set('data.bonus_in_ctc', '1')
        ->call('goTo', 3)->assertSee('Over the CTC')->assertSee('Set aside monthly, paid once a year')
        ->set('data.sample_ctc', 660000)->assertSee('Not due: Basic and DA are above 21,000')
        ->call('goTo', 4)->assertSeeInOrder(['Company PF', 'Over the CTC', 'Statutory bonus', 'Part of the CTC']);
    $page->call('sendForApproval')->assertNotified();

    $version = $standard->versions()->getQuery()->where('status', 'pending_approval')->sole();
    expect($version->ctcChoices())->toBe(['pf_in_ctc' => false, 'bonus_in_ctc' => true, 'pf_charges_in_ctc' => true])
        ->and($version->change_note)->toBe('Changed: Company PF is part of the CTC → Company PF is over the CTC; PF admin and EDLI charges are part of the CTC → PF admin and EDLI charges are over the CTC; Statutory bonus is over the CTC → Statutory bonus is part of the CTC.')
        ->and(fn () => $version->update(['pf_in_ctc' => true]))->toThrow(CompensationRuleViolation::class, 'Only a draft');
});

it('goes with a structure to its next version and to a copy of it', function () {
    Filament::getPanel('admin')->boot();
    $version = approveStructureVersion('STANDARD', '2026-12-01', [], ['pf_in_ctc' => false]);
    $next = app(CompensationStructures::class)->newVersion($version->structure, $this->admin, '2027-01-01');
    expect($next->ctcChoices())->toBe(['pf_in_ctc' => false, 'bonus_in_ctc' => false, 'pf_charges_in_ctc' => true])
        ->and(app(StructureBuilder::class)->load($version->structure))->toMatchArray(['pf_in_ctc' => 0, 'bonus_in_ctc' => 0]);

    Livewire::test(SalaryStructureBuilder::class)->set('data.name', 'Copied')->call('next')->assertSet('data.pf_in_ctc', 1)
        ->set('data.start', 'copy')->set('data.copy_from', $version->salary_structure_id)->assertSet('data.pf_in_ctc', 0)->assertSet('data.bonus_in_ctc', 0);
});

it('leaves the checksum of a version without a choice as it was', function () {
    $structures = app(CompensationStructures::class);
    $checksum = fn ($version) => (fn () => $this->checksum($version))->call($structures);
    $version = approveStructureVersion('STANDARD', '2026-12-01');
    $plain = $checksum($version);

    // The parts the checksum was made of before the choice existed.
    $options = ['ctc_mode' => 'ctc', 'balancing_component_id' => $version->balancingComponentId()];
    expect($plain)->toBe($version->checksum)->toBe(hash('sha256', json_encode([
        $version->only(['salary_structure_id', 'version', 'currency', 'pay_frequency', 'company_id', 'grade_ids', 'applicability']), $version->effective_from->toDateString(),
        $version->components()->get()->map(fn ($c) => $c->only(['salary_component_id', 'formula_override', 'pay_nature', 'frequency', 'sort_order']))->all(),
        ...($version->parameters ? [$version->parameters] : []),
        ...($options['balancing_component_id'] !== null ? [$options] : []),
    ])));

    $version->setRawAttributes(['pf_in_ctc' => false] + $version->getAttributes());
    $pfOver = $checksum($version);
    // 2026-12-22: the PF charges join it only when over the CTC, so a version of 2026-12-21 keeps its checksum.
    expect($pfOver)->not->toBe($plain)->toBe(hash('sha256', json_encode([
        $version->only(['salary_structure_id', 'version', 'currency', 'pay_frequency', 'company_id', 'grade_ids', 'applicability']), $version->effective_from->toDateString(),
        $version->components()->get()->map(fn ($c) => $c->only(['salary_component_id', 'formula_override', 'pay_nature', 'frequency', 'sort_order']))->all(),
        ...($version->parameters ? [$version->parameters] : []),
        ...($options['balancing_component_id'] !== null ? [$options] : []),
        ['pf_in_ctc' => false, 'bonus_in_ctc' => false],
    ])));

    $version->setRawAttributes(['pf_in_ctc' => true, 'pf_charges_in_ctc' => false] + $version->getAttributes());
    expect($checksum($version))->not->toBe($plain)->not->toBe($pfOver);
});

/*
| Owner, 2026-12-22: the PF administration and EDLI charges can be over the CTC on their own, the company's PF still in it.
*/

it('pays the PF charges on top of the CTC when the structure has them over it, whatever the balancing formula takes off', function (string $special) {
    // 12% of half the pay comes out of the CTC, the charges on it do not: 47,170 + 2,830.
    $totals = ($this->preview)(['pf_charges_in_ctc' => false], $special)['totals'];
    expect($totals)->toMatchArray(['gross' => 47170.0, 'gross_monthly' => 47170.0, 'pf_employer' => 2830.0, 'pf_in_ctc' => true, 'pf_over_ctc' => false, 'pf_charges_in_ctc' => false,
        'breakup' => 50000.0, 'difference' => 0.0])
        ->and($totals['pf_charges'])->toBeGreaterThan(0.0)
        // Inside, as before: 46,949 + 2,817 + twice 117.
        ->and(($this->preview)([], $special)['totals'])->toMatchArray(['gross' => 46949.0, 'pf_charges' => 234.0, 'pf_charges_in_ctc' => true, 'breakup' => 50000.0]);
})->with([
    'PF named' => 'max(0, ctc_monthly - basic - hra - conv - pf_employer)',
    'PF not named' => 'max(0, ctc_monthly - basic - hra - conv)',
    'from gross pay' => 'max(0, gross_monthly - basic - hra - conv)',
]);

it('pays the PF charges on top of the CTC from the version that has them over it', function () {
    $employee = salariedEmployee(600000);
    approveStructureVersion('STANDARD', '2026-12-01', [], ['pf_charges_in_ctc' => false]);
    $november = ($this->calc)($employee, 2026, 11);
    $december = ($this->calc)($employee, 2026, 12);

    expect($november->gross())->toBe(46949.0)->and($november->inputs['segments'][0])->not->toHaveKey('pf_charges_over_ctc')
        ->and($december->gross())->toBe(47170.0)->and($december->gross() + $december->amount('PF_ER'))->toBe(50000.0)->and($december->amount('PF_ADMIN'))->toBeGreaterThan(0.0)
        ->and($december->inputs['segments'][0])->toMatchArray(['pf_charges_over_ctc' => true])->not->toHaveKey('pf_over_ctc')
        ->and($december->inputs['segments'][0]['employer_in_ctc'])->toHaveKey('pf_employer')->not->toHaveKey('pf_charges');
});

it('lists the PF charges over the CTC on the salary card, and leaves them out of the letter', function () {
    $employee = salariedEmployee(600000);
    approveStructureVersion('STANDARD', '2026-12-01', [], ['pf_charges_in_ctc' => false]);
    $revisions = app(SalaryRevisions::class);
    $segment = $revisions->inForce($employee, today());
    $pay = $revisions->breakup($segment, $revisions->figures($employee, $segment));

    expect(array_keys($pay['employer']))->toBe(['PF_ER'])->and(array_keys($pay['employer_over']))->toBe(['PF_ADMIN', 'GRATUITY'])
        ->and($pay['gross'] + $pay['employer_total'])->toBe($pay['ctc_monthly'])->toBe(50000.0);

    $annexure = collect(app(LetterContext::class)->salaryFor($employee, $segment, today())['annexure']->toArray());
    expect($annexure->pluck('label')->all())->toContain('Employer PF')->not->toContain('PF administration and EDLI charges');
});

it('asks about the PF charges in the structure builder only while the company PF is part of the CTC', function () {
    Filament::getPanel('admin')->boot();
    $standard = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();

    $page = Livewire::test(SalaryStructureBuilder::class, ['structureId' => $standard->id])->assertSet('data.pf_charges_in_ctc', 1)
        ->call('goTo', 1)->assertSee('PF admin & EDLI charges')
        ->set('data.pf_in_ctc', '0')->assertDontSee('PF admin & EDLI charges')
        ->set('data.pf_in_ctc', '1')->set('data.pf_charges_in_ctc', '0')
        ->call('goTo', 3)->assertSeeInOrder(['Employer PF', 'Total (CTC)', 'PF administration and insurance (EDLI)', 'Over the CTC'])
        ->call('goTo', 4)->assertSeeInOrder(['Company PF', 'Part of the CTC', 'PF admin & EDLI charges', 'Over the CTC']);
    $page->call('sendForApproval')->assertNotified();

    $version = $standard->versions()->getQuery()->where('status', 'pending_approval')->sole();
    expect($version->ctcChoices())->toBe(['pf_in_ctc' => true, 'bonus_in_ctc' => false, 'pf_charges_in_ctc' => false])
        ->and($version->change_note)->toBe('Changed: PF admin and EDLI charges are part of the CTC → PF admin and EDLI charges are over the CTC.');
});
