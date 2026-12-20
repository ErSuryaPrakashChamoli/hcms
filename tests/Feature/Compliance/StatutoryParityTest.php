<?php

use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\RuleVerifications;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Compliance\Services\TaxComputer;
use App\Domain\Compliance\Services\TaxEstimator;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\PayrollComputation;
use App\Domain\Payroll\Services\SalaryProposalPreview;
use App\Support\Tenancy\TenantContext;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| 2026-11-29 statutory audit: one statutory rule → one engine → many consumers. For the same employee, month and rule
| versions, payroll, the salary preview (salary change wizard, Employee 360 → Rewards), the salary structure preview and
| the revision breakup must give the same statutory amounts; the engine's preview path (contributionsOn / employerPfOn)
| must agree with payroll's own (apply); the employee's tax regime comparison must use payroll's tax arithmetic; and each
| month must use the rule version in force on its own dates.
*/

beforeEach(function () {
    $this->travelTo('2026-12-10 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $this->company = payrollCompany(['pt_state' => 'MH']);
    $this->calc = fn ($employee, int $year, int $month) => app(PayrollCalculator::class)->calculate($employee, PayrollPeriod::for($this->company, $year, $month));
});

it('gives payroll, the salary preview, the structure preview and the revision breakup the same statutory amounts', function (int $ctc) {
    // December: Maharashtra deducts PT and collects LWF that month, so every scheme is exercised.
    $employee = salariedEmployee($ctc, ['task.view'], '2026-12-01');
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $figures = app(SalaryProposalPreview::class)->figures($employee, $segment);
    $payroll = ($this->calc)($employee, 2026, 12);
    $breakup = app(SalaryRevisions::class)->breakup($segment, $figures);

    // 2026-12-02: a deduction made only in some months (Maharashtra LWF: June and December) is worked out by the same
    // engine but kept out of the monthly figures and named with its months, so a breakup's take-home is the same in
    // every month. Regular lines + those named lines = payroll's lines for the month.
    $periodic = collect($figures['estimate']['some_months'])->whereNull('instead_of')->mapWithKeys(fn (array $r) => [$r['code'] => (float) $r['amount']]);
    $estimated = collect([...$figures['estimate']['employee'], ...$figures['estimate']['employer']])->mapWithKeys(fn ($l) => [$l['code'] => (float) $l['amount']])->merge($periodic);
    $statutory = collect($payroll->lines)->whereIn('code', ['PF_EE', 'PF_ER', 'PF_ADMIN', 'ESI_EE', 'ESI_ER', 'PT', 'LWF_EE', 'LWF_ER'])->mapWithKeys(fn ($l) => [$l['code'] => (float) $l['amount']]);
    $inBreakup = collect([...$breakup['deductions'], ...$breakup['employer'], ...$breakup['employer_over']])->except('GRATUITY')->map(fn ($l) => (float) $l['amount']);

    expect($statutory->keys()->all())->toContain('PF_EE', 'PT', 'LWF_EE')
        ->and($periodic->keys()->all())->toContain('LWF_EE')
        ->and($estimated->sortKeys()->all())->toBe($statutory->sortKeys()->all())
        // Owner, 2026-12-20: of the company's LWF the breakup has what the CTC sets aside for it each month (150 a year here),
        // in the CTC and never over it, whichever months it is paid in.
        ->and($inBreakup->except('LWF_ER')->sortKeys()->all())->toBe($statutory->except($periodic->keys()->all())->sortKeys()->all())
        ->and((float) $breakup['employer']['LWF_ER']['amount'])->toBe(13.0)->and($breakup['employer_over'])->not->toHaveKey('LWF_ER')
        ->and(abs((float) $figures['preview']['totals']['gross'] - $payroll->gross()))->toBeLessThan(0.01)
        ->and((float) $figures['preview']['totals']['pf_employer'])->toBe($payroll->amount('PF_ER'))
        ->and(round((float) $figures['preview']['totals']['pf_wages'], 2))->toBe(round((float) collect($payroll->lines)->firstWhere('code', 'PF_EE')['basis']['wages'], 2));
})->with([
    'ESI covered' => [240000],
    'just under the ESI ceiling' => [480000],
    'above the ESI ceiling' => [600000],
    'PF at the wage ceiling' => [1200000],
]);

it('works out PF and ESI the same way in the engine\'s preview path as in payroll, at every wage around the ceilings', function () {
    $employee = salariedEmployee(600000, ['task.view'], '2026-12-01');
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $period = PayrollPeriod::for($this->company, 2026, 12);
    $basic = SalaryComponent::query()->where('code', 'BASIC')->sole();
    $engine = app(StatutoryEngine::class);

    foreach ([1000, 5280, 14999, 15000, 15001, 20999, 21000, 21001, 24999, 25000, 25001, 60000] as $wages) {
        foreach ([true, false] as $restrict) {
            EmployeeStatutoryDetail::query()->updateOrCreate(['employee_id' => $employee->id], ['pf_applicable' => true, 'esic_applicable' => true]);
            $c = new PayrollComputation($employee->refresh(), $period, $segment);
            $c->fromComponent($basic, (float) $wages);
            $engine->apply($c);
            $preview = $engine->contributionsOn((float) $wages, (float) $wages, $period->end_date, $engine->restrictsPf($c));

            expect($c->amount('PF_EE'))->toBe($preview['pf']['employee'], "PF employee at {$wages}")
                ->and($c->amount('PF_ER'))->toBe($preview['pf']['employer'], "PF employer at {$wages}")
                ->and($engine->employerPfOn((float) $wages, $period->end_date, $engine->restrictsPf($c)))->toBe($c->amount('PF_ER'))
                ->and($c->amount('ESI_EE'))->toBe($preview['esi']['employee'], "ESI employee at {$wages}")
                ->and($c->has('ESI_EE'))->toBe($preview['esi']['covered'], "ESI coverage at {$wages}");
        }
    }
});

it('compares tax regimes for the employee with payroll\'s own tax arithmetic, marginal relief and surcharge included', function () {
    $rule = app(ComplianceRules::class)->resolve('TDS', '2026-04-01');
    $tax = app(TaxComputer::class);

    // ₹12,20,000 taxable in the new regime: marginal relief caps the tax at the ₹20,000 above ₹12 lakh (plus cess).
    expect($tax->annualTax($rule, 'new', 1220000)['annual_tax'])->toBe(20800.0)
        ->and($tax->annualTax($rule, 'new', 1200000)['annual_tax'])->toBe(0.0)
        // Surcharge above ₹50 lakh.
        ->and($tax->annualTax($rule, 'new', 6000000)['surcharge'])->toBeGreaterThan(0.0);

    // An employee whose CTC gives ₹12,20,000 after the standard deduction: the comparison shows payroll's figure.
    $employee = salariedEmployee(1295000, ['task.view'], '2026-12-01');
    $estimate = app(TaxEstimator::class)->compare($employee, '2026-27', []);
    expect($estimate['new']['taxable'])->toBe(1220000.0)
        ->and($estimate['new']['tax'])->toBe($tax->annualTax($rule, 'new', 1220000)['annual_tax'])
        ->and($estimate['old']['tax'])->toBe($tax->annualTax($rule, 'old', $estimate['old']['taxable'])['annual_tax']);
});

it('uses each month\'s own rule version: the day before, the day of and after a change, and a leap-year month end', function () {
    $esi = app(ComplianceRules::class)->resolve('ESI', today());   // the version in force (v2 since the audit corrected v1)
    $v = (int) $esi->version;
    $admin = platformAdmin();
    $publish = fn (array $p, string $from) => app(TenantContext::class)->bypass(fn () => app(RuleVerifications::class)->publishLawChange($esi, $p + $esi->payload(), $from, 'Test change', $admin));
    $v2 = $publish(['wage_ceiling' => 25000], '2027-04-01');
    $rules = app(ComplianceRules::class);

    expect($rules->resolve('ESI', '2027-03-31')->version)->toBe($v)
        ->and($rules->resolve('ESI', '2027-04-01')->version)->toBe($v + 1)
        ->and($rules->resolve('ESI', '2027-04-02')->version)->toBe($v + 1)
        // Financial-year change: the TDS version of each tax year.
        ->and($rules->resolve('TDS', '2026-03-31')->effective_from->toDateString())->toBe('2025-04-01')
        ->and($rules->resolve('TDS', '2026-04-01')->effective_from->toDateString())->toBe('2026-04-01');

    // ₹6 lakh: wages under the Codes ₹23,585 — above ₹21,000 (March), within ₹25,000 (April).
    $employee = salariedEmployee(600000);
    $march = ($this->calc)($employee, 2027, 3);
    $april = ($this->calc)($employee, 2027, 4);
    expect($march->has('ESI_EE'))->toBeFalse()
        ->and(collect($march->inputs['rules_consulted'])->firstWhere('rule_code', 'ESI')['rule_version'])->toBe($v)
        ->and($april->has('ESI_EE'))->toBeTrue()
        ->and(collect($april->lines)->firstWhere('code', 'ESI_EE')['basis'])->toMatchArray(['rule_version' => $v + 1, 'rule_checksum' => $v2->checksum, 'effective_from' => '2027-04-01'])
        // A later version never reaches back: March again, after April was worked out.
        ->and(($this->calc)($employee, 2027, 3)->has('ESI_EE'))->toBeFalse();

    // Leap year: a change from 29 February 2028 governs February 2028 (its period ends that day), not the 28th.
    $v3 = $publish(['wage_ceiling' => 30000], '2028-02-29');
    expect($rules->resolve('ESI', '2028-02-28')->version)->toBe($v + 1)
        ->and($rules->resolve('ESI', '2028-02-29')->is($v3))->toBeTrue()
        ->and(collect(($this->calc)($employee, 2028, 2)->inputs['rules_consulted'])->firstWhere('rule_code', 'ESI')['rule_version'])->toBe($v + 2);
});
