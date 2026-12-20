<?php

use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compensation\Services\StructureBuilder;
use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\FormulaEngine;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\SalaryProposalPreview;
use App\Domain\Payroll\Services\StructureFormulas;
use App\Domain\Payroll\Support\FormulaVariables;
use App\Filament\Pages\SalaryStructureBuilder;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Livewire\Compensation\CurrentSalary;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PayrollTestHelpers.php';

/*
| Owner, 2026-12-10 (live: annual CTC 4,17,828 with gratuity inside it, basic at least 25,000, HRA capped at
| ctc_monthly - basic): the CTC is the only figure uploaded; gross pay is what is left once all the employer pays by law
| (since December 2026 the PF charges and ESI too) and gratuity come out of it. gross_monthly says so in a formula, and a breakup that comes to more than the CTC says so.
*/

const CAPPED_ON_CTC = 'min(0.5 * basic, ctc_monthly - basic)';
const CAPPED_ON_GROSS = 'min(0.5 * basic, gross_monthly - basic)';

beforeEach(function () {
    $this->travelTo('2026-12-10 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->company = payrollCompany(['pt_state' => 'UP', 'gratuity_in_ctc' => true]);
    $this->formulas = app(StructureFormulas::class);
    $this->line = fn (string $code, int $sort, ?string $override = null) => ['component' => SalaryComponent::query()->where('code', $code)->firstOrFail(), 'formula_override' => $override, 'sort_order' => $sort];
    // The live structure: basic half of CTC but at least 25,000, HRA capped, special allowance the rest of CTC.
    $this->lines = fn (string $hra) => [($this->line)('BASIC', 10, 'max(ctc_monthly * 0.5, 25000)'), ($this->line)('HRA', 20, $hra),
        ($this->line)('SPECIAL', 90, 'max(0, ctc_monthly - basic - hra - pf_employer)')];
    $this->preview = fn (float $ctc, string $hra, bool $pf = false) => $this->formulas->preview(($this->lines)($hra), [], [
        'ctc_annual' => $ctc, 'days' => 30, 'on' => '2026-12-31', 'pf_applies' => $pf, 'esi_applies' => false, 'gratuity_in_ctc' => true]);
});

it('reproduces the live breakup: HRA capped on ctc_monthly pays the gratuity on top of the CTC, and says which formula does it', function () {
    $preview = ($this->preview)(417828, CAPPED_ON_CTC);
    $t = $preview['totals'];
    $rows = collect($preview['rows'])->pluck('monthly', 'code');

    expect($rows->all())->toBe(['BASIC' => 25000.0, 'HRA' => 9819.0, 'SPECIAL' => 0.0])
        ->and($t['gross'])->toBe(34819.0)->and($t['gratuity'])->toBe(1202.0)
        ->and($t['breakup'])->toBe(36021.0)->and($t['difference'])->toBe(-1202.0)
        ->and(implode(' ', $preview['warnings']))->toContain('HRA takes what is left of ctc_monthly')->toContain('use gross_monthly there');
});

it('takes gratuity out of the CTC before the earnings when HRA is capped on gross_monthly', function () {
    $preview = ($this->preview)(417828, CAPPED_ON_GROSS);
    $t = $preview['totals'];
    $rows = collect($preview['rows'])->pluck('monthly', 'code');

    // 34,819 a month = gross 33,617 + gratuity 1,202 (no PF for this employee; whole rupees since 2026-12-11).
    expect($preview['errors'])->toBe([])
        ->and($rows->all())->toBe(['BASIC' => 25000.0, 'HRA' => 8617.0, 'SPECIAL' => 0.0])
        ->and($t['gross'])->toBe(33617.0)->and($t['gross_monthly'])->toBe(33617.0)->and($t['gratuity'])->toBe(1202.0)
        ->and($t['breakup'])->toBe(34819.0)->and($t['difference'])->toBe(0.0)
        ->and(implode(' ', $preview['warnings']))->not->toContain('what is left of ctc_monthly');

    // With PF: employer PF and its charges come out of the CTC too, so gross + PF + gratuity is still the CTC, high or low.
    foreach ([360000, 600000] as $ctc) {
        $t = ($this->preview)($ctc, CAPPED_ON_GROSS, true)['totals'];
        expect($t['pf_employer'])->toBeGreaterThan(0.0)->and($t['pf_in_ctc'])->toBeTrue()
            ->and($t['gross_monthly'])->toBe($t['gross'])
            ->and(round($t['gross'] + $t['pf_employer'] + $t['pf_charges'] + $t['gratuity'], 2))->toBe(round($ctc / 12, 2))
            ->and($t['difference'])->toBe(0.0);
    }

    // Over and above CTC (the company's other choice): gross_monthly leaves only employer PF and its charges out.
    $over = $this->formulas->preview(($this->lines)(CAPPED_ON_GROSS), [], ['ctc_annual' => 600000, 'days' => 30, 'on' => '2026-12-31', 'pf_applies' => true, 'esi_applies' => false])['totals'];
    expect($over['gratuity_in_ctc'])->toBeFalse()->and($over['gross_monthly'])->toBe(round(50000 - $over['pf_employer'] - $over['pf_charges'], 2))->and($over['difference'])->toBe(0.0);
});

it('balances on gross_monthly without taking gratuity off twice', function () {
    $lines = [($this->line)('BASIC', 10, 'ctc_monthly * 0.5'), ($this->line)('HRA', 20, '0.4 * basic'), ($this->line)('SPECIAL', 90, 'max(0, gross_monthly - basic - hra)')];
    $preview = $this->formulas->preview($lines, [], ['ctc_annual' => 600000, 'days' => 30, 'on' => '2026-12-31', 'pf_applies' => true, 'esi_applies' => false, 'gratuity_in_ctc' => true]);
    $t = $preview['totals'];

    expect($preview['errors'])->toBe([])->and($this->formulas->balancingCode($lines))->toBe('SPECIAL')
        ->and(collect($preview['rows'])->firstWhere('code', 'SPECIAL')['note'])->toBeNull()
        ->and(round($t['gross'] + $t['pf_employer'] + $t['pf_charges'] + $t['gratuity'], 2))->toBe(50000.0)->and($t['difference'])->toBe(0.0)
        ->and(implode(' ', $preview['warnings']))->not->toContain('no balancing component');
});

it('lists gross_monthly, refuses it in a structure built from amounts, and warns when a formula takes PF off it again', function () {
    expect(FormulaVariables::reserved())->toContain('gross_monthly')
        ->and($this->formulas->check(($this->lines)(CAPPED_ON_GROSS))['errors'])->toBe([]);

    $components = $this->formulas->check([($this->line)('BASIC', 10, 'gross_monthly * 0.5')], [], ['ctc_mode' => 'components']);
    expect($components['errors'][0])->toContain('BASIC uses gross_monthly');

    $twice = $this->formulas->check([($this->line)('BASIC', 10, 'ctc_monthly * 0.5'), ($this->line)('SPECIAL', 90, 'max(0, gross_monthly - basic - pf_employer)')]);
    expect($twice['warnings'])->toContain('SPECIAL takes pf_employer off gross_monthly, which already leaves it out: it counts twice.');
});

it('pays what the preview shows, and the salary card and checks say when the breakup is over the CTC', function () {
    Filament::getPanel('admin')->boot();
    $employee = salariedEmployee(417828, ['task.view'], '2026-01-01', []);
    EmployeeStatutoryDetail::query()->updateOrCreate(['employee_id' => $employee->id], ['pf_applicable' => false, 'esic_applicable' => false]); // as live: no PF, no ESI
    $structures = app(CompensationStructures::class);
    $standard = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();
    $useHra = function (string $hra, string $from) use ($structures, $standard) {
        $draft = $structures->newVersion($standard, $this->admin, $from);
        $rows = $draft->components()->with('component')->get()->map(fn ($c) => ['formula_override' => match ($c->component->code) {
            'BASIC' => 'max(ctc_monthly * 0.5, 25000)', 'HRA' => $hra, default => $c->formula_override,
        }] + $c->only(['salary_component_id', 'pay_nature', 'frequency', 'sort_order']))->all();
        $structures->updateDraft($draft, ['components' => $rows], $this->admin);
        $structures->approve($structures->submit($draft, $this->admin), tenantUser($this->tenant, ['compensation.approve']));
    };
    $figures = fn () => app(SalaryProposalPreview::class)->for($employee->refresh(), app(SalaryRevisions::class)->inForce($employee, Carbon::parse('2026-12-31')));
    $card = fn () => Livewire::test(CurrentSalary::class, ['ownerRecord' => $employee->refresh(), 'pageClass' => ViewEmployee::class]);

    // As live: over the CTC by the gratuity provision, and said so.
    $useHra(CAPPED_ON_CTC, '2026-11-01');
    $check = collect($figures()['checks'])->firstWhere('check', 'ctc');
    expect($check['state'])->toBe('attention')->and($check['text'])->toBe('The breakup is ₹1,202 a month more than the CTC of ₹34,819.');
    $card()->assertSee('Breakup and CTC')->assertSee('Comes to')->assertSee('₹1,202 a month over the CTC of ₹34,819.');

    // Capped on gross pay: it adds up, and payroll pays the preview's figures.
    $useHra(CAPPED_ON_GROSS, '2026-12-01');
    $f = $figures();
    $t = $f['preview']['totals'];
    expect(collect($f['checks'])->firstWhere('check', 'ctc'))->toMatchArray(['state' => 'ok', 'text' => 'The breakup adds up to the CTC.'])
        ->and($t['difference'])->toBe(0.0);
    $card()->assertSee('CTC a month')->assertDontSee('over the CTC of');

    $c = app(PayrollCalculator::class)->calculate($employee->refresh(), PayrollPeriod::for($this->company, 2026, 12));
    $rows = collect($f['preview']['rows'])->pluck('monthly', 'code');
    expect($c->exceptions)->not->toContain(fn ($e) => $e['type'] === 'formula_error')
        ->and($c->amount('BASIC'))->toBe($rows['BASIC'])->and($c->amount('HRA'))->toBe($rows['HRA'])->and($c->amount('SPECIAL'))->toBe($rows['SPECIAL'])
        ->and(round($c->gross() + $c->amount('PF_ER') + $t['gratuity'], 2))->toBe(34819.0);
});

it('tries the builder sample with gratuity inside CTC when a company keeps it there', function () {
    Filament::getPanel('admin')->boot();
    Livewire::test(SalaryStructureBuilder::class)->assertOk()->assertSet('data.sample_gratuity', true);

    CompanyStatutoryProfile::query()->update(['gratuity_in_ctc' => false]);
    Livewire::test(SalaryStructureBuilder::class)->assertSet('data.sample_gratuity', false);
});

it('gives a statutory bonus recipe in whole rupees: up to 21,000 of wages, on at most 7,000, at 8.33%', function () {
    $recipe = collect(FormulaVariables::RECIPES)->first(fn (array $r) => str_starts_with($r[0], 'Statutory bonus a month'))[1];
    $bonus = fn (float $basic) => app(FormulaEngine::class)->evaluate($recipe, fn (string $name) => $name === 'basic' ? $basic : null);

    expect($recipe)->toBe('if(basic <= 21000, round(min(basic, 7000) * 8.33 / 100), 0)')
        ->and($bonus(6000))->toEqual(500)->and($bonus(15000))->toEqual(583)->and($bonus(21000))->toEqual(583)
        ->and($bonus(21000.5))->toEqual(0)->and($bonus(25000))->toEqual(0);
});

it('accepts gross_monthly and the bonus recipe in the builder, and its check adds up to the CTC', function () {
    $id = fn (string $code) => (string) SalaryComponent::query()->where('code', $code)->value('id');
    // The live rows: basic 50% of CTC at least 25,000, HRA capped on gross pay, the bonus recipe, special the rest of CTC.
    $rows = [
        ['component' => $id('BASIC'), 'how' => 'percent_ctc', 'value' => 50, 'min' => 25000, 'max' => null, 'nature' => 'fixed'],
        ['component' => $id('HRA'), 'how' => 'formula', 'formula' => CAPPED_ON_GROSS, 'nature' => 'fixed'],
        ['component' => $id('BONUS'), 'how' => 'formula', 'formula' => 'if(basic <= 21000, round(min(basic, 7000) * 8.33 / 100), 0)', 'nature' => 'fixed'],
        ['component' => $id('SPECIAL'), 'how' => 'balance', 'nature' => 'fixed'],
    ];
    $builder = app(StructureBuilder::class);
    expect($builder->compile($rows, 'ctc', $this->admin)['problems'])->toBe([]);

    $check = $builder->preview($rows, 'ctc', ['ctc' => 417828, 'pf' => false, 'esi' => false, 'gratuity_in_ctc' => true, 'on' => '2026-12-31'], $this->admin);
    $monthly = collect($check['rows'])->mapWithKeys(fn (array $r) => [$r['key'] => $r['monthly']]);
    expect($check['problems'])->toBe([])
        ->and($monthly[$id('BASIC')])->toBe(25000.0)->and($monthly[$id('HRA')])->toBe(8617.0)->and($monthly[$id('BONUS')])->toBe(0.0)
        ->and($check['totals']['gross'])->toBe(33617.0)->and($check['totals']['gratuity'])->toBe(1202.0)->and($check['totals']['difference'])->toBe(0.0)
        ->and($check['warnings'])->toBe([]);
});
