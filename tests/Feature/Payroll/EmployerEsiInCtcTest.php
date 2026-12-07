<?php

use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Compensation\Services\StructureBuilder;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\StructureFormulas;
use App\Domain\Payroll\Support\FormulaVariables;
use App\Filament\Pages\SalaryStructureBuilder;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PayrollTestHelpers.php';

/* Owner, 2026-12-07: employer ESI inside CTC (esi_employer), and employee PF / ESI on the builder's Check step. */

const ESI_SPECIAL = 'max(0, ctc_monthly - basic - hra - conv - pf_employer - esi_employer)';

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->company = payrollCompany();
    $this->structures = app(CompensationStructures::class);
    $this->formulas = app(StructureFormulas::class);
    $this->standard = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();
    $this->line = fn (string $code, int $sort, ?string $override = null) => ['component' => SalaryComponent::query()->where('code', $code)->firstOrFail(), 'formula_override' => $override, 'sort_order' => $sort];
    // The Standard structure (BASIC 40% of CTC, HRA 50% of basic, CONV fixed, SPECIAL the rest), SPECIAL as given.
    $this->lines = fn (?string $special = null) => [($this->line)('BASIC', 10), ($this->line)('HRA', 20), ($this->line)('CONV', 30), ($this->line)('SPECIAL', 40, $special)];
    $this->preview = fn (float $ctc, ?string $special = null, array $inputs = []) => $this->formulas->preview(($this->lines)($special), [], $inputs + ['ctc_annual' => $ctc, 'values' => ['CONV' => 1600], 'days' => 30, 'on' => '2026-09-30']);
});

it('keeps employer ESI inside CTC: the balancing component gives it up and the breakup still comes to CTC', function () {
    $preview = ($this->preview)(252000, ESI_SPECIAL);
    $t = $preview['totals'];
    $rows = collect($preview['rows'])->pluck('monthly', 'code');
    $esi = app(StatutoryEngine::class)->esiOn($t['esi_eligibility_wages'], $t['esi_wages'], '2026-09-30');

    expect($preview['errors'])->toBe([])
        ->and($t['esi_in_ctc'])->toBeTrue()->and($t['esi_covered'])->toBeTrue()
        ->and($t['esi_employer'])->toBeGreaterThan(0.0)->toBe($esi['employer'])
        ->and($t['esi_employee'])->toBe($esi['employee'])->toBeGreaterThan(0.0)
        ->and($t['pf_employee'])->toBe($t['pf_employer'])
        ->and($rows['SPECIAL'])->toBe(round(21000 - $rows['BASIC'] - $rows['HRA'] - $rows['CONV'] - $t['pf_employer'] - $t['esi_employer'], 2))
        ->and($t['breakup'])->toBe(21000.0)->and($t['difference'])->toBe(0.0);

    // Over and above CTC (the Standard formula): the same ESI is worked out and shown, but the CTC does not hold it.
    $over = ($this->preview)(252000)['totals'];
    expect($over['esi_in_ctc'])->toBeFalse()->and($over['esi_covered'])->toBeTrue()->and($over['esi_employer'])->toBeGreaterThan(0.0)
        ->and($over['breakup'])->toBe(21000.0)->and($over['gross'])->toBeGreaterThan($t['gross']);
});

it('tests ESI cover on the wages left once employer ESI is out of CTC, and has none above the ceiling', function () {
    // 45,000 a month: half of gross pay is above 21,000 with employer ESI over CTC, within it once ESI comes out of CTC.
    $inside = ($this->preview)(540000, ESI_SPECIAL)['totals'];
    $over = ($this->preview)(540000)['totals'];
    expect($over['esi_covered'])->toBeFalse()->and($over['esi_eligibility_wages'])->toBeGreaterThan(21000.0)
        ->and($inside['esi_covered'])->toBeTrue()->and($inside['esi_eligibility_wages'])->toBeLessThanOrEqual(21000.0)
        ->and($inside['esi_employer'])->toBeGreaterThan(0.0)->and($inside['difference'])->toBe(0.0);

    // Well above the ceiling: nothing is taken out, so the breakup is the Standard one.
    $high = ($this->preview)(900000, ESI_SPECIAL);
    $standard = ($this->preview)(900000);
    expect($high['totals'])->toMatchArray(['esi_covered' => false, 'esi_employer' => 0.0, 'esi_employee' => 0.0, 'difference' => 0.0])
        ->and(collect($high['rows'])->pluck('monthly', 'code')->all())->toBe(collect($standard['rows'])->pluck('monthly', 'code')->all());

    // An employee ESI does not apply to gets nothing taken out either.
    $off = ($this->preview)(252000, ESI_SPECIAL, ['esi_applies' => false]);
    expect($off['totals'])->toMatchArray(['esi_applies' => false, 'esi_employer' => 0.0, 'esi_employee' => 0.0, 'difference' => 0.0])
        ->and(collect($off['rows'])->pluck('monthly', 'code')->all())->toBe(collect(($this->preview)(252000, null, ['esi_applies' => false])['rows'])->pluck('monthly', 'code')->all());
});

it('pays what the preview shows: the balancing component less employer ESI, and ESI on the rest', function () {
    $employee = salariedEmployee(252000, ['task.view'], '2026-01-01');
    $draft = $this->structures->newVersion($this->standard, $this->admin, '2026-09-01');
    $rows = $draft->components()->with('component')->get()
        ->map(fn ($c) => ['formula_override' => $c->component->code === 'SPECIAL' ? ESI_SPECIAL : $c->formula_override] + $c->only(['salary_component_id', 'pay_nature', 'frequency', 'sort_order']))->all();
    $this->structures->updateDraft($draft, ['components' => $rows], $this->admin);
    $this->structures->approve($this->structures->submit($draft, $this->admin), tenantUser($this->tenant, ['compensation.approve']));

    $c = app(PayrollCalculator::class)->calculate($employee->fresh(), PayrollPeriod::for($this->company, 2026, 9));
    $preview = ($this->preview)(252000, ESI_SPECIAL);

    expect($c->exceptions)->not->toContain(fn ($e) => $e['type'] === 'formula_error')
        ->and($c->amount('SPECIAL'))->toBe(collect($preview['rows'])->firstWhere('code', 'SPECIAL')['monthly'])
        ->and($c->amount('ESI_ER'))->toBe($preview['totals']['esi_employer'])
        ->and($c->amount('ESI_EE'))->toBe($preview['totals']['esi_employee'])
        ->and(round($c->gross() + $c->amount('PF_ER') + $c->amount('ESI_ER'), 2))->toBe(21000.0);
});

it('lists esi_employer, refuses it in a structure built from amounts, and writes it into the remainder when asked', function () {
    expect(FormulaVariables::reserved())->toContain('esi_employer')
        ->and($this->formulas->check(($this->lines)(ESI_SPECIAL))['errors'])->toBe([]);

    $components = $this->formulas->check([($this->line)('BASIC', 10, 'esi_employer')], [], ['ctc_mode' => 'components']);
    expect($components['errors'][0])->toContain('BASIC uses esi_employer');

    $special = SalaryComponent::query()->where('code', 'SPECIAL')->firstOrFail();
    expect($this->formulas->balancingFormula(($this->lines)(), $special))->toBe('max(0, ctc_monthly - basic - hra - conv - pf_employer)')
        ->and($this->formulas->balancingFormula(($this->lines)(), $special, true))->toBe('max(0, ctc_monthly - basic - hra - conv - pf_employer - esi_employer)');
});

it('asks in the builder whether employer ESI is part of CTC, and shows employee PF, ESI and take-home on the check', function () {
    Filament::getPanel('admin')->boot();

    // A new structure: part of CTC unless changed; the check shows ESI for a CTC within the ceiling.
    $page = Livewire::test(SalaryStructureBuilder::class)->assertOk()->assertSet('data.employer_esi', 'in_ctc')
        ->set('data.name', 'Shop floor')->set('data.company_id', $this->company->id)->call('next')->call('next')->call('next')->assertSet('step', 3)
        ->set('data.sample_ctc', 252000)
        ->assertSee('Employer ESI')->assertSee('ESI (employee)')->assertSee('of ESI wages')->assertSee('Take-home');
    $page->set('data.sample_ctc', 900000)->assertSee('Not covered: ESI wages');
    $page->call('next')->assertSee('Part of CTC')->call('saveDraft')->assertNotified();

    $version = SalaryStructure::query()->where('name', 'Shop floor')->sole()->versions()->sole();
    expect($version->components()->get()->contains(fn ($line) => str_contains((string) $line->formula_override, 'esi_employer')))->toBeTrue()
        ->and(app(StructureBuilder::class)->load($version->structure)['employer_esi'])->toBe('in_ctc');

    // The Standard structure keeps employer ESI over and above CTC until someone changes it.
    expect(app(StructureBuilder::class)->load($this->standard)['employer_esi'])->toBe('over_ctc');
});
