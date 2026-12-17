<?php

use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\ComplianceRuleNotice;
use App\Domain\Compliance\Models\EmployeeTaxDeclaration;
use App\Domain\Compliance\Models\EpfReturnEntry;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\InvestmentDeclarations;
use App\Domain\Compliance\Services\Returns\EpfReturns;
use App\Domain\Compliance\Services\RuleVerifications;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Compliance\Support\InvestmentCatalogue;
use App\Domain\Compliance\Support\TaxSections;
use App\Domain\Employment\Models\Employee;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\PayrollComputation;
use App\Http\Controllers\Form12bbController;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';
require_once __DIR__.'/ComplianceTestHelpers.php';

/*
| Statutory closure, 2026-12-16. EPF v4 settles the September 2026 wage month (D64: EPFO wage-ceiling FAQs Q7 — each part
| of the month on its own ceiling, by days); TDS v5 names deductions and forms under the Income-tax Act, 2025 for tax years
| from 2026-27 (ITD transition FAQ Q6.24) and counts home-loan interest in the old regime. The open notices stay open until
| a platform administrator links these versions on screen; that path is exercised here, not taken by the pack.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-16 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    ['company' => $this->company, 'establishment' => $this->establishment] = complianceCompany();
    $this->rules = app(ComplianceRules::class);
    // PF on a fixed wage: one basic line, so wages under the Labour Codes equal it.
    $this->pf = function (Employee $employee, int $year, int $month, float $wages, array $inputs = []): PayrollComputation {
        $period = PayrollPeriod::for($this->company, $year, $month);
        $c = new PayrollComputation($employee->refresh(), $period, app(SalaryRevisions::class)->inForce($employee, $period->end_date));
        $c->inputs = $inputs;
        $c->fromComponent(SalaryComponent::query()->where('code', 'BASIC')->sole(), $wages);
        app(StatutoryEngine::class)->apply($c);

        return $c;
    };
    $this->line = fn (PayrollComputation $c, string $code) => collect($c->lines)->firstWhere('code', $code);
});

it('puts EPF v4 in force from 17 Sep 2026 as the correction of v3, splitting a month the change falls in', function () {
    $v4 = $this->rules->resolve('EPF', '2026-09-30');

    expect($v4->version)->toBe(4)
        ->and($v4->corrects->version)->toBe(3)
        ->and($v4->param('change_within_month'))->toBe('split_by_days')
        ->and($v4->param('wage_ceiling'))->toBe(25000)
        ->and($v4->verification_status)->toBe(ComplianceRule::REVIEW) // evidence attached; verifying stays a second administrator's step
        ->and($this->rules->resolve('EPF', '2026-09-16')->version)->toBe(1);
});

it('works out September 2026 as EPFO\'s FAQ Q7 scenario C: ₹15,000 × 16/30 + ₹20,000 × 14/30 (D64)', function () {
    $employee = statutoryEmployee(240000, $this->establishment, '100200300701');
    $c = ($this->pf)($employee, 2026, 9, 20000.0);
    $ee = ($this->line)($c, 'PF_EE');
    $er = ($this->line)($c, 'PF_ER');

    // EPF wages ₹17,333.33; EE 12% ₹2,080; EPS 8.33% ₹1,443.87 → ₹1,444; EPF A/c 1 ₹636; EDLI and admin 0.5% ₹86.67 each.
    expect($ee['basis']['base'])->toBe(17333.33)
        ->and($ee['basis']['eps_wages'])->toBe(17333.33)
        ->and($ee['basis']['edli_wages'])->toBe(17333.33)
        ->and($c->amount('PF_EE'))->toBe(2080.0)
        ->and($c->amount('PF_ER'))->toBe(2080.0)
        ->and($er['basis']['eps'])->toBe(1444.0)
        ->and($er['basis']['epf'])->toBe(636.0)
        ->and($c->amount('PF_ADMIN'))->toBe(174.0)
        ->and($ee['basis']['rule_version'])->toBe(4)
        ->and(collect($ee['basis']['split'])->map(fn ($p) => [$p['from'], $p['to'], $p['days'], $p['of_days']])->all())->toBe([
            ['2026-09-01', '2026-09-16', 16, 30],
            ['2026-09-17', '2026-09-30', 14, 30],
        ])
        ->and(collect($c->inputs['rules_consulted'])->where('rule_code', 'EPF')->pluck('rule_version')->sort()->values()->all())->toBe([1, 4]);
});

it('caps each part of September at its own ceiling when PF is not restricted, and pays EPS on the ceilings only', function () {
    payrollCompany(['pf_restrict_to_ceiling' => false]);
    $employee = statutoryEmployee(600000, $this->establishment, '100200300702');
    $c = ($this->pf)($employee, 2026, 9, 30000.0);
    $ee = ($this->line)($c, 'PF_EE');

    // EPF on the whole ₹30,000; EPS and EDLI on ₹15,000 × 16/30 + ₹25,000 × 14/30 = ₹19,666.67.
    expect($ee['basis']['base'])->toBe(30000.0)
        ->and($c->amount('PF_EE'))->toBe(3600.0)
        ->and($ee['basis']['eps_wages'])->toBe(19666.67)
        ->and($ee['basis']['edli_wages'])->toBe(19666.67)
        ->and(($this->line)($c, 'PF_ER')['basis']['eps'])->toBe(round((15000 * 16 / 30 + 25000 * 14 / 30) * 0.0833))
        ->and($c->amount('PF_ADMIN'))->toBe(round(19666.67 * 0.005) + round(30000 * 0.005));
});

it('leaves months before the change and from October whole: one version, no split', function () {
    $employee = statutoryEmployee(240000, $this->establishment, '100200300703');
    $august = ($this->pf)($employee, 2026, 8, 20000.0);
    $october = ($this->pf)($employee, 2026, 10, 20000.0);

    expect(($this->line)($august, 'PF_EE')['basis'])->toMatchArray(['base' => 15000.0, 'rule_version' => 1, 'eps_wages' => 15000.0])
        ->and(($this->line)($august, 'PF_EE')['basis'])->not->toHaveKey('split')
        ->and($august->amount('PF_EE'))->toBe(1800.0)
        ->and(($this->line)($october, 'PF_EE')['basis'])->toMatchArray(['base' => 20000.0, 'rule_version' => 4, 'eps_wages' => 20000.0, 'edli_wages' => 20000.0])
        ->and(($this->line)($october, 'PF_EE')['basis'])->not->toHaveKey('split')
        ->and($october->amount('PF_EE'))->toBe(2400.0)
        ->and(($this->line)($october, 'PF_ER')['basis']['eps'])->toBe(1666.0)
        ->and($october->amount('PF_ADMIN'))->toBe(200.0);
});

it('splits by the days the employee was eligible for pay: a joiner from the change, a leaver before it, a joiner inside it', function () {
    $employee = statutoryEmployee(600000, $this->establishment, '100200300704');

    // Joined on 17 Sep: every paid day is under v4 — one part, the ₹25,000 ceiling.
    $joiner = ($this->pf)($employee, 2026, 9, 28000.0, ['eligible_from' => '2026-09-17', 'eligible_to' => '2026-09-30']);
    expect(($this->line)($joiner, 'PF_EE')['basis'])->toMatchArray(['base' => 25000.0, 'rule_version' => 4])
        ->and(($this->line)($joiner, 'PF_EE')['basis'])->not->toHaveKey('split');

    // Left on 10 Sep: every paid day is under v1 — the ₹15,000 ceiling, recorded as the part it was worked out on.
    $leaver = ($this->pf)($employee, 2026, 9, 18000.0, ['eligible_from' => '2026-09-01', 'eligible_to' => '2026-09-10']);
    $basis = ($this->line)($leaver, 'PF_EE')['basis'];
    expect($basis['base'])->toBe(15000.0)
        ->and($leaver->amount('PF_EE'))->toBe(1800.0)
        ->and($basis['split'])->toHaveCount(1)
        ->and($basis['split'][0])->toMatchArray(['rule_id' => $this->rules->resolve('EPF', '2026-09-16')->id, 'days' => 10, 'of_days' => 10]);

    // Joined on 10 Sep: 7 of 21 paid days at ₹15,000, 14 at ₹25,000.
    $mid = ($this->pf)($employee, 2026, 9, 40000.0, ['eligible_from' => '2026-09-10', 'eligible_to' => '2026-09-30']);
    expect(($this->line)($mid, 'PF_EE')['basis']['base'])->toBe(round(15000 * 7 / 21 + 25000 * 14 / 21, 2))
        ->and(collect(($this->line)($mid, 'PF_EE')['basis']['split'])->pluck('days')->all())->toBe([7, 14]);
});

it('keeps 16 and 17 September on their own sides of the change, and never caps wages below the ceilings', function () {
    $employee = statutoryEmployee(600000, $this->establishment, '100200300706');
    $base = fn (PayrollComputation $c) => ($this->line)($c, 'PF_EE')['basis'];

    // Left on 16 Sep, the last day of v1: all 16 days at ₹15,000.
    $leaver = $base(($this->pf)($employee, 2026, 9, 30000.0, ['eligible_from' => '2026-09-01', 'eligible_to' => '2026-09-16']));
    expect($leaver['base'])->toBe(15000.0)->and($leaver['split'])->toHaveCount(1)
        ->and($leaver['split'][0])->toMatchArray(['rule_id' => $this->rules->resolve('EPF', '2026-09-16')->id, 'days' => 16, 'of_days' => 16]);

    // Joined on 16 Sep: one day at ₹15,000, fourteen at ₹25,000.
    $joiner = $base(($this->pf)($employee, 2026, 9, 30000.0, ['eligible_from' => '2026-09-16', 'eligible_to' => '2026-09-30']));
    expect(collect($joiner['split'])->map(fn ($p) => [$p['from'], $p['to'], $p['days']])->all())->toBe([['2026-09-16', '2026-09-16', 1], ['2026-09-17', '2026-09-30', 14]])
        ->and($joiner['base'])->toBe(round(15000 * 1 / 15 + 25000 * 14 / 15, 2));

    // Below both ceilings the wages count in full, split or not; exactly ₹25,000 meets the old ceiling only up to 16 Sep.
    $low = ($this->pf)($employee, 2026, 9, 12000.0);
    expect($base($low)['base'])->toBe(12000.0)->and($low->amount('PF_EE'))->toBe(1440.0)
        ->and($base(($this->pf)($employee, 2026, 9, 25000.0))['base'])->toBe(round(15000 * 16 / 30 + 25000 * 14 / 30, 2));
});

it('keeps every tax year on its own TDS version: 2025-26 on the 1961 Act, 2026-27 on the latest correction', function () {
    $old = $this->rules->resolve('TDS', '2026-03-31');
    $new = $this->rules->resolve('TDS', '2026-04-01');
    $chain = [];
    for ($rule = $new; $rule !== null; $rule = $rule->corrects) {
        $chain[] = $rule->version;
    }

    expect($old->version)->toBe(1)->and($old->effective_from->toDateString())->toBe('2025-04-01')->and($old->effective_to->toDateString())->toBe('2026-03-31')
        ->and($old->parameters)->not->toHaveKey('legal_basis')
        ->and($this->rules->resolve('TDS', '2025-04-01')->id)->toBe($old->id)
        ->and($new->version)->toBe(5)->and($chain)->toBe([5, 4, 3, 2])
        ->and($new->param('legal_basis'))->toMatchArray(['act' => 'Income-tax Act, 2025', 'section' => '392(1)', 'tax_year' => '2026-27'])
        ->and($this->rules->resolve('TDS', '2027-03-31')->id)->toBe($new->id)
        // The corrected versions stay stored for the record; none of them is used for a date any more.
        ->and(ComplianceRule::query()->where('code', 'TDS')->whereNull('state')->orderBy('version')->pluck('version')->all())->toBe([1, 2, 3, 4, 5]);
});

it('dates Punjab and Tamil Nadu LWF from their official gazettes, as corrections waiting for a second administrator', function () {
    $pb = $this->rules->resolve('LWF', '2014-12-20', 'PB');
    $tn = $this->rules->resolve('LWF', '2026-12-31', 'TN');

    expect($pb->version)->toBe(2)->and($pb->corrects->version)->toBe(1)->and($pb->effective_from->toDateString())->toBe('2014-12-15')
        ->and($pb->parameters)->toMatchArray(['employee_amount' => 5, 'employer_amount' => 20])
        ->and($tn->version)->toBe(2)->and($tn->corrects->version)->toBe(1)->and($tn->effective_from->toDateString())->toBe('2022-12-02')
        ->and($tn->parameters)->toMatchArray(['months' => [12], 'employee_amount' => 20, 'employer_amount' => 40]);
    foreach ([$pb, $tn] as $rule) {
        // Evidence submitted with the gazette copies (checksums checked on attach); the deduction months are not in the
        // amending texts, so the gap stays visible and nothing verifies the version on its own.
        expect($rule->verification_status)->toBe(ComplianceRule::REVIEW)
            ->and($rule->evidenceDocuments()->count())->toBeGreaterThan(0)
            ->and(app(RuleVerifications::class)->coverageGaps($rule))->toBe(['months not confirmed']);
    }
    // Until Punjab v2 is verified, its own placeholder-dated v1 (same amounts) keeps resolving from 2015.
    expect($this->rules->resolve('LWF', '2026-12-31', 'PB')->version)->toBe(1)
        ->and($this->rules->resolve('LWF', '2022-12-01', 'TN')->version)->toBe(1);
});

it('traces the ₹21,000 bonus eligibility to the gazette on egazette.gov.in, leaving nothing unconfirmed for the verifier', function () {
    $bonus = $this->rules->resolve('BONUS', '2026-01-01');

    expect($bonus->version)->toBe(2)->and($bonus->param('eligibility_ceiling'))->toBe(21000)
        ->and($bonus->verification_status)->toBe(ComplianceRule::REVIEW)
        ->and(app(RuleVerifications::class)->coverageGaps($bonus))->toBe([])
        ->and($bonus->evidenceDocuments()->pluck('sha256')->all())->toContain('992562df47a37f8873aacea73807e1ed8364939de44f711c62f88168f3a1b15b');
});

it('files the September ECR with the EPS and EDLI wages payroll worked out', function () {
    statutoryEmployee(600000, $this->establishment, '100200300705');
    $run = finalizedPayroll($this->company, 2026, 9, tenantUser($this->tenant, ['payroll.*', 'employee.*']), tenantUser($this->tenant, ['payroll.*', 'employee.*']));
    ['generator' => $generator] = complianceUsers($this->tenant);
    app(EpfReturns::class)->generate($this->establishment, 2026, 9, $generator);

    $entry = EpfReturnEntry::query()->sole();
    $basis = PayrollEntry::query()->where('payroll_run_id', $run->id)->sole()->lines->firstWhere('code', 'PF_EE')->basis;

    expect($basis)->toHaveKey('split')
        ->and((float) $entry->calc_epf_wages)->toBe((float) $basis['base'])
        ->and((float) $entry->calc_eps_wages)->toBe((float) $basis['eps_wages'])
        ->and((float) $entry->calc_edli_wages)->toBe((float) $basis['edli_wages'])
        ->and($entry->export_eps_wages)->toBe((int) round($basis['eps_wages']));
});

it('names deductions and forms under the Income-tax Act, 2025 from tax year 2026-27, and the 1961 Act before it', function () {
    expect(TaxSections::forYear('2025-26'))->toMatchArray(['act' => 'Income-tax Act, 1961', '80C' => 'Section 80C', 'declaration_form' => 'Form No. 12BB', 'certificate_form' => 'Form No. 16'])
        ->and(TaxSections::forYear('2026-27'))->toMatchArray(['act' => 'Income-tax Act, 2025', '80C' => 'Section 123', '80D' => 'Section 126', '80CCD1B' => 'Section 124(3)', '80E' => 'Section 129',
            '80G' => 'Section 133', '80TTA' => 'Section 153(2)(a)', '24B' => 'Section 22(2)', 'declaration_form' => 'Form No. 124', 'previous_employer_form' => 'Form No. 122', 'certificate_form' => 'Form No. 130'])
        ->and(TaxSections::newAct('2025-26'))->toBeFalse()
        ->and(TaxSections::newAct('2026-27'))->toBeTrue()
        ->and(TaxSections::translate('Savings and investments (Section 80C)', '2026-27'))->toBe('Savings and investments (Section 123)')
        ->and(TaxSections::translate('80C savings', '2026-27'))->toBe('Section 123 savings')
        ->and(TaxSections::translate('Something else under 80C', '2026-27'))->toBe('Something else under section 123')
        ->and(TaxSections::translate('Proof: Form 16, Form 12B or payslips', '2026-27'))->toBe('Proof: Form No. 130, Form No. 122 or payslips')
        ->and(TaxSections::translate('Section 80CCD(2) employer NPS', '2026-27'))->toBe('Section 124(1), (2) employer NPS')
        ->and(TaxSections::translate('Savings and investments (Section 80C)', '2025-26'))->toBe('Savings and investments (Section 80C)')
        ->and(InvestmentCatalogue::code('80C', '2026-27'))->toBe('Section 123')
        ->and(InvestmentCatalogue::code('80C', '2025-26'))->toBe('80C')
        ->and(InvestmentCatalogue::code('HRA_RENT', '2026-27'))->toBe('HRA')
        ->and(InvestmentCatalogue::meta('80D', '2026-27')['title'])->toBe('Health insurance (Section 126)')
        ->and(InvestmentCatalogue::item('80C.pension_plan', '2026-27')['label'])->not->toContain('80CCC')
        ->and(InvestmentCatalogue::item('80C.ppf')['label'])->toBe('Public Provident Fund (PPF)'); // stored keys and raw items unchanged
});

it('prints Form No. 124 for tax year 2026-27 and Form No. 12BB for 2025-26', function () {
    $employee = salariedEmployee(1200000, ['payroll.payslip'], from: '2025-04-01');
    $declarations = app(InvestmentDeclarations::class);
    foreach (['2025-26', '2026-27'] as $year) {
        $declarations->save($this->hr, $employee, $year, ['regime' => 'old', 'items' => ['80C.ppf' => ['amount' => 50000]]], true);
    }
    $new = EmployeeTaxDeclaration::query()->where('financial_year', '2026-27')->sole();
    $old = EmployeeTaxDeclaration::query()->where('financial_year', '2025-26')->sole();

    $this->get(Form12bbController::url($new))->assertOk()->assertSee('FORM NO. 124')->assertSee('Section 123')->assertSee('rule 205')->assertDontSee('FORM NO. 12BB');
    $this->get(Form12bbController::url($old))->assertOk()->assertSee('FORM NO. 12BB')->assertSee('80C')->assertDontSee('FORM NO. 124');
});

it('counts home-loan interest in the old regime from TDS v5, up to its ₹2,00,000 limit', function () {
    $v5 = $this->rules->resolve('TDS', '2026-04-01');
    $employee = salariedEmployee(1800000, ['payroll.payslip'], from: '2026-01-01');
    app(InvestmentDeclarations::class)->save($this->hr, $employee, '2026-27', ['regime' => 'old', 'items' => ['24B.self_occupied' => ['amount' => 250000]]], true);
    $tax = app(PayrollCalculator::class)->calculate($employee->refresh(), PayrollPeriod::for($this->company, 2026, 12))->inputs['tax'];

    expect($v5->version)->toBe(5)
        ->and($v5->corrects->version)->toBe(4)
        ->and($v5->param('old.house_property_interest_limit'))->toBe(200000)
        ->and($v5->param('new.house_property_interest_limit'))->toBeNull()
        ->and($tax['house_property_loss'])->toBe(200000.0)
        ->and($tax)->not->toHaveKey('house_property_not_counted');
});

it('lets a platform administrator resolve each open EPF and TDS notice with the correcting version, and nothing resolves them on its own', function () {
    $open = fn () => ComplianceRuleNotice::query()->where('status', ComplianceRuleNotice::OPEN)->whereIn('code', ['EPF', 'TDS'])->get();
    expect($open())->toHaveCount(7); // syncing the new versions resolved none of them

    $epf = $this->rules->resolve('EPF', '2026-09-30');
    $tds = $this->rules->resolve('TDS', '2026-04-01');
    $admin = platformAdmin();
    foreach ($open() as $notice) {
        $rule = $notice->code === 'EPF' ? $epf : $tds;
        app(TenantContext::class)->bypass(fn () => app(RuleVerifications::class)->resolveNotice($notice, $rule, $admin, "Resolved by {$rule->label()}."));
    }

    expect($open())->toHaveCount(0)
        ->and(ComplianceRuleNotice::query()->whereIn('code', ['EPF', 'TDS'])->pluck('resolved_by_rule_id')->unique()->sort()->values()->all())->toBe(collect([$epf->id, $tds->id])->sort()->values()->all())
        ->and($epf->refresh()->verification_status)->not->toBe(ComplianceRule::VERIFIED)
        ->and($tds->refresh()->verification_status)->not->toBe(ComplianceRule::VERIFIED);
});

it('exempts a person above 60 in Assam whose year\'s salary is up to ₹5 lakh (FTX.76/2006/2), and nobody else', function () {
    $rule = $this->rules->resolve('PT', '2026-12-31', 'AS');
    $p = $rule->parameters;
    $pt = fn (float $wages, string $born, string $on = '2026-12-31') => StatutoryEngine::professionalTax($p, $wages, 12, null, 'new', Carbon\Carbon::parse($born), Carbon\Carbon::parse($on));

    expect($rule->version)->toBe(2)
        ->and($rule->corrects->version)->toBe(1)
        ->and($rule->verification_status)->toBe(ComplianceRule::REVIEW)
        ->and($pt(30000, '1960-01-01'))->toMatchArray(['amount' => 0.0, 'due' => true])
        ->and($pt(30000, '1960-01-01')['basis']['age_exempt_above'])->toBe(60)
        ->and($pt(30000, '1966-12-31')['amount'])->toBe(208.0)          // 60 on the last day of the month: not above 60
        ->and($pt(30000, '1966-12-30')['amount'])->toBe(0.0)            // 60 and a day
        ->and($pt(45000, '1960-01-01')['amount'])->toBe(208.0)          // ₹5.4 lakh a year: over the limit
        ->and($pt(30000, '1980-01-01')['amount'])->toBe(208.0)
        ->and($pt(20000, '1980-01-01')['amount'])->toBe(180.0)
        ->and(StatutoryEngine::professionalTax($p, 30000, 12)['amount'])->toBe(208.0)  // no date of birth: charged
        ->and($this->rules->resolve('PT', '2025-04-01', 'AS'))->toBeNull();             // before the 2025 schedule
});
