<?php

use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Compliance\Services\TaxComputer;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\SalaryProposalPreview;
use App\Domain\Payroll\Support\BonusBasis;
use App\Domain\Website\Support\CalculatorRules;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| 2026-11-29 statutory audit ("one statutory rule → one engine → many consumers"): the public website's CTC calculator runs
| in the browser, so its arithmetic is a JavaScript copy (resources/js/statutory-math.js). These tests run that copy in
| Node and hold it to the payroll engine: professional tax and LWF for every state rule in the pack, every month and a
| grid of wages; and a whole month from CTC (gross, wages under the Labour Codes, PF, ESI, gratuity) against the salary
| preview and payroll for the same structure (Basic 40% of CTC, HRA 50% of Basic, special allowance balancing).
*/

/** Run cases through the website's arithmetic in Node. */
function websiteMath(array $cases): array
{
    $process = new Process(['node', base_path('tests/js/statutory-math-runner.mjs')], base_path(), null, json_encode(['cases' => $cases]), 60);
    $process->mustRun();

    return json_decode($process->getOutput(), true);
}

beforeEach(function () {
    if ((new ExecutableFinder)->find('node') === null) {
        $this->markTestSkipped('Node is not installed: the website calculator parity cannot be run here.');
    }
    $this->travelTo('2026-12-10 09:00:00');
    syncComplianceRules();
});

it('works out professional tax and LWF exactly as the payroll engine for every state rule, month and wage', function () {
    $pack = collect(require database_path('data/compliance/in.php'));
    $wages = [0, 3000, 7500, 7501, 9999.99, 10000, 10001, 12000, 15000, 18750, 18751, 20000, 21000, 24999, 25000, 25001, 30000, 33333.33, 40000, 50000, 75000, 150000, 400000];
    $cases = [];
    $expected = [];
    foreach ($pack->where('code', 'PT') as $rule) {
        foreach ($wages as $pay) {
            foreach (range(1, 12) as $month) {
                $cases[] = ['fn' => 'ptFor', 'args' => [$rule['parameters'], $pay, $month]];
                $expected[] = ["PT {$rule['state']} v{$rule['version']} pay {$pay} month {$month}", StatutoryEngine::professionalTax($rule['parameters'], (float) $pay, $month, null, 'new')['amount']];
            }
        }
    }
    foreach ($pack->where('code', 'LWF') as $rule) {
        foreach ($wages as $pay) {
            foreach (range(1, 12) as $month) {
                $php = StatutoryEngine::labourWelfareFund($rule['parameters'], (float) $pay, $month);
                $cases[] = ['fn' => 'lwfFor', 'args' => [$rule['parameters'], $pay, $month]];
                $expected[] = ["LWF {$rule['state']} v{$rule['version']} pay {$pay} month {$month}", $php === null ? null : ['ee' => (float) $php['employee'], 'er' => (float) $php['employer']]];
            }
        }
    }

    $results = websiteMath($cases);
    $mismatches = [];
    foreach ($expected as $i => [$label, $want]) {
        $got = $results[$i];
        $same = is_array($want) ? (is_array($got) && abs($got['ee'] - $want['ee']) < 0.005 && abs($got['er'] - $want['er']) < 0.005) : ($want === null ? $got === null : abs((float) $got - (float) $want) < 0.005);
        if (! $same) {
            $mismatches[] = "{$label}: website ".json_encode($got).', payroll '.json_encode($want);
        }
    }

    expect(count($cases))->toBeGreaterThan(10000)->and($mismatches)->toBe([]);
});

it('splits a CTC into the same gross, wages, PF, ESI and gratuity as the salary preview and payroll', function (int $ctc, bool $gratuityInCtc, string $state = 'KA') {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $company = payrollCompany(['pt_state' => $state, 'lwf_state' => $state, 'gratuity_in_ctc' => $gratuityInCtc]);
    // The structure the website assumes: Basic 40% of CTC, HRA 50% of Basic, the special allowance balancing (no conveyance).
    $employee = salariedEmployee($ctc, ['task.view'], '2026-12-01', ['CONV' => 0]);
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $figures = app(SalaryProposalPreview::class)->figures($employee, $segment);
    $payroll = app(PayrollCalculator::class)->calculate($employee, PayrollPeriod::for($company, 2026, 12));

    $monthly = $ctc / 12;
    [$web] = websiteMath([['fn' => 'settleCtc', 'args' => [['monthly' => $monthly, 'basic' => round($monthly * 0.4), 'gratuityInCtc' => $gratuityInCtc, 'lwf' => CalculatorRules::states()[$state]['lwf']], CalculatorRules::ctc()]]]);
    $estimate = $figures['estimate'];
    $line = fn (string $code) => collect([...$estimate['employee'], ...$estimate['employer']])->firstWhere('code', $code)['amount'] ?? 0.0;
    $totals = $figures['preview']['totals'];

    expect(CompanyStatutoryProfile::query()->where('company_id', $company->id)->value('gratuity_in_ctc'))->toBe($gratuityInCtc)
        // Gross pay and wages under the Labour Codes: in the whole rupees the structure pays (WholeRupees).
        ->and(abs($web['gross'] - (float) $totals['gross']))->toBeLessThan(0.02)
        ->and(abs($web['gross'] - $payroll->gross()))->toBeLessThan(0.02)
        ->and(abs($web['wages'] - (float) $totals['pf_wages']))->toBeLessThan(0.02)
        // PF, ESI: the same rupees.
        ->and((float) $web['pf'])->toBe((float) $line('PF_EE'))->and((float) $web['pf'])->toBe($payroll->amount('PF_EE'))
        ->and((float) $web['esiEmployee'])->toBe((float) $line('ESI_EE'))->and((float) $web['esiEmployee'])->toBe($payroll->amount('ESI_EE'))
        // Owner, 2026-12-20: all the company pays by law is inside the CTC, what the structure takes out of it for each.
        ->and((float) $web['pfEmployer'])->toBe((float) $totals['pf_employer'])
        ->and((float) $web['pfCharges'])->toBe((float) $totals['pf_charges'])
        ->and((float) $web['esiEmployer'])->toBe((float) $totals['esi_employer'])
        // The gratuity provision.
        ->and(abs($web['gratuity'] - (float) $totals['gratuity']))->toBeLessThan(0.02)
        ->and((float) $web['lwfMonth'])->toBe((float) $totals['lwf_employer'])->and((float) $web['lwfYear'])->toBe((float) $totals['lwf_employer_year']);

    // Payroll posts the same, or a little less where a rupee more pay would ask for more than is left: never over the CTC.
    foreach (['PF_ER' => 'pfEmployer', 'PF_ADMIN' => 'pfCharges', 'ESI_ER' => 'esiEmployer'] as $code => $key) {
        expect($web[$key] - $payroll->amount($code))->toBeGreaterThanOrEqual(0.0)->toBeLessThanOrEqual($code === 'PF_ADMIN' ? 2.0 : 1.0);
    }
})->with([
    'ESI covered, gratuity over CTC' => [180000, false],
    'ESI covered, gratuity in CTC' => [240000, true],
    'ESI covered, gratuity and welfare fund in CTC' => [252000, true],
    'just under the ESI ceiling' => [480000, false],
    'above the ESI ceiling' => [600000, true],
    'PF at the ceiling' => [1200000, false],
    'high CTC, gratuity in CTC' => [3600000, true],
    'welfare fund twice a year' => [480000, false, 'MH'],
    'welfare fund every month, on the pay' => [180000, true, 'HR'],
    'no welfare fund' => [480000, false, 'UP'],
]);

it('reads every figure from the rules in force, with the engine\'s own rounding', function () {
    $r = CalculatorRules::ctc();

    expect($r)->toMatchArray(['pf_round' => 'nearest', 'esi_round' => 'ceil', 'pf_ceiling' => 25000, 'esi_ceiling' => 21000])
        ->and(abs($r['gratuity'] - 15 / 26 / 12))->toBeLessThan(1e-9);
});

/*
| Owner, 2026-11-29: the income tax, PF and statutory bonus calculators, held to the payroll code the same way — the
| year's tax under each regime against TaxComputer::annualTax for every TDS version in the pack, a month's PF against a
| payroll run's PF lines, and the bonus range against BonusBasis.
*/

/** A rule version from the pack, as payroll reads it, without a database row. */
function packRule(array $entry): ComplianceRule
{
    return (new ComplianceRule)->forceFill(['code' => $entry['code'], 'version' => $entry['version'], 'name' => $entry['name'], 'parameters' => $entry['parameters']]);
}

it('works out the year\'s income tax exactly as payroll for every TDS version, regime, age and income', function () {
    $incomes = [0, 250000, 300000, 400000, 400010, 500000, 500010, 700000, 800000, 1000000, 1200000, 1200010, 1210000, 1250000, 1260000, 1275000, 1500000, 2400000,
        2400010, 5000000, 5000010, 5050000, 5100000, 10000000, 10000010, 10100000, 20000000, 20050000, 50000000, 50300000, 60000000];
    $computer = app(TaxComputer::class);
    $cases = [];
    $expected = [];
    foreach (collect(require database_path('data/compliance/in.php'))->where('code', 'TDS') as $entry) {
        $rule = packRule($entry);
        foreach (['new', 'old'] as $regime) {
            foreach ([null, 45, 65, 85] as $age) {
                foreach ($incomes as $income) {
                    $cases[] = ['fn' => 'annualTax', 'args' => [$entry['parameters'], $regime, $income, $age]];
                    $expected[] = ["TDS v{$entry['version']} {$regime} age ".($age ?? '?')." income {$income}", $computer->annualTax($rule, $regime, (float) $income, $age)];
                }
            }
        }
    }

    $results = websiteMath($cases);
    $mismatches = [];
    foreach ($expected as $i => [$label, $want]) {
        $got = $results[$i];
        $same = (float) $got['annual_tax'] === (float) $want['annual_tax']
            && collect(['tax', 'rebate', 'surcharge', 'cess'])->every(fn ($k) => abs((float) $got[$k] - (float) $want[$k]) < 0.011);
        if (! $same) {
            $mismatches[] = "{$label}: website ".json_encode($got).', payroll '.json_encode($want);
        }
    }

    expect(count($cases))->toBeGreaterThan(900)->and($mismatches)->toBe([]);
});

it('settles known tax-year 2026-27 cases: nil to ₹12.75 lakh of salary, marginal relief above, surcharge capped in the new regime', function () {
    $rules = CalculatorRules::figures('income_tax')['params'];
    [$nil, $relief, $old, $rich, $nps] = websiteMath([
        ['fn' => 'taxFor', 'args' => [['salary' => 1275000], $rules, 'new']],
        ['fn' => 'taxFor', 'args' => [['salary' => 1300000], $rules, 'new']],
        ['fn' => 'taxFor', 'args' => [['salary' => 1500000, 'basicDa' => 600000, 'hra' => 300000, 'rent' => 360000, 'metro' => true, 'pt' => 2500, 'c80' => 200000, 'health' => 30000, 'nps1b' => 50000, 'homeLoan' => 250000, 'age' => 40], $rules, 'old']],
        ['fn' => 'taxFor', 'args' => [['salary' => 60075000], $rules, 'new']],
        ['fn' => 'taxFor', 'args' => [['salary' => 1500000, 'basicDa' => 600000, 'npsEmployer' => 100000, 'government' => true], $rules, 'old']],
    ]);

    expect($nil)->toMatchArray(['taxable' => 1200000, 'annual_tax' => 0])
        // ₹12,25,000 taxable: slab tax ₹63,750, but no more tax than the ₹25,000 above ₹12 lakh, plus 4% cess.
        ->and($relief)->toMatchArray(['taxable' => 1225000, 'tax' => 25000, 'annual_tax' => 26000])
        // HRA: least of ₹3,00,000, ₹3,60,000 − ₹60,000, 50% of ₹6,00,000 → ₹3,00,000; 80C capped at ₹1,50,000, 80D at
        // ₹25,000, 80CCD(1B) ₹50,000; home-loan interest at ₹2,00,000; PT ₹2,500 → ₹15,00,000 − 3,00,000 − 50,000 − 2,500
        // − 2,00,000 − 2,25,000 = ₹7,22,500 → slab tax 12,500 + 44,500 = 57,000 + 4% cess.
        ->and($old)->toMatchArray(['hraExempt' => 300000, 'housePropertyLoss' => 200000, 'chapterVia' => 225000, 'taxable' => 722500, 'annual_tax' => 59280])
        // The new regime's surcharge stops at 25% (37% above ₹5 crore in the old).
        ->and((float) $rich['surcharge'])->toBe(round($rich['tax'] * 0.25, 2))
        // A government employer's NPS counts up to 14% of basic + DA in the old regime too (s.124(1)(a)): ₹84,000.
        ->and($nps['deductions']['80CCD2'])->toBe(84000);
});

it('splits a month\'s PF exactly as payroll: employee, employer, pension and the employer\'s charges', function (int $ctc) {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $company = payrollCompany(['pt_state' => 'KA']);
    $employee = salariedEmployee($ctc, ['task.view'], '2026-12-01', ['CONV' => 0]);
    $payroll = app(PayrollCalculator::class)->calculate($employee, PayrollPeriod::for($company, 2026, 12));
    $basis = collect($payroll->lines)->firstWhere('code', 'PF_ER')['basis'];
    $capped = abs($basis['base'] - min($basis['wages'], 25000)) < 0.01;

    [$web] = websiteMath([['fn' => 'pfMonth', 'args' => [['wages' => $basis['wages'], 'cap' => $capped, 'age' => 30], CalculatorRules::figures('pf')['params']]]]);

    expect((float) $web['employee'])->toBe($payroll->amount('PF_EE'))
        ->and((float) $web['employer'])->toBe($payroll->amount('PF_ER'))
        ->and((float) $web['eps'])->toBe((float) $basis['eps'])
        ->and((float) ($web['edli'] + $web['admin']))->toBe($payroll->amount('PF_ADMIN'));
})->with(['below the ceiling' => [240000], 'at the ceiling' => [750000], 'above the ceiling' => [1800000]]);

it('gives the statutory bonus range and eligibility payroll gives, on the BONUS rule in force', function () {
    $rule = app(ComplianceRules::class)->resolve('BONUS', today());
    $cases = [];
    $expected = [];
    foreach ([5000, 7000, 12000, 18000, 21000, 21001, 30000] as $wages) {
        foreach ([12, 7, 1] as $months) {
            $row = BonusBasis::row(null);
            $row['months'] = $months;
            $row['days'] = $months * 30.0;
            $row['wages'] = $wages * $months;
            $row['bonus_wages'] = min($wages, (float) $rule->param('calculation_ceiling')) * $months;
            $wages > (float) $rule->param('eligibility_ceiling') ? $row['over_ceiling'] = $months : $row['under_ceiling'] = $months;
            [$status] = BonusBasis::determine($row, $rule);
            $cases[] = ['fn' => 'bonusFor', 'args' => [['wages' => $wages, 'months' => $months, 'worked' => true], CalculatorRules::figures('bonus')['params']]];
            $expected[] = [$wages, $months, $row['bonus_wages'], BonusBasis::minimum($row['bonus_wages'], $rule), BonusBasis::maximum($row['bonus_wages'], $rule), $status !== BonusBasis::INELIGIBLE];
        }
    }

    foreach (websiteMath($cases) as $i => $web) {
        [$wages, $months, $bonusWages, $minimum, $maximum, $eligible] = $expected[$i];
        expect([(float) $web['bonusWages'], (float) $web['minimum'], (float) $web['maximum'], $web['eligible']])->toBe([(float) $bonusWages, $minimum, $maximum, $eligible], "wages {$wages} × {$months}");
    }
    // A minimum wage above ₹7,000 raises the base (S.O. 4710(E)): ₹15,000 wages, ₹12,000 minimum wage → 8.33% of ₹1,44,000.
    [$raised] = websiteMath([['fn' => 'bonusFor', 'args' => [['wages' => 15000, 'months' => 12, 'minimumWage' => 12000], CalculatorRules::figures('bonus')['params']]]]);
    expect($raised)->toMatchArray(['cap' => 12000, 'raisedByMinimumWage' => true, 'bonusWages' => 144000, 'minimum' => 12000, 'maximum' => 28800]);
});
