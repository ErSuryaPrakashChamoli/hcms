<?php

namespace App\Domain\Compliance\Services;

use App\Domain\Claims\Services\ReimbursementBills;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\TdsEmployeeInvestment;
use App\Domain\Employment\Models\Employee;
use App\Domain\Payroll\Services\PayrollComputation;
use Carbon\CarbonInterface;

/**
 * Salary TDS by annual projection: (YTD actuals + this month + projected remaining months)
 * → deductions per regime → slab tax → rebate → surcharge → cess; the balance is spread over the
 * remaining months of the year. Phase 7: the tax year, the year-to-date and the months remaining
 * follow the salary PAYMENT date (s.192 of the 1961 Act up to 31 Mar 2026; s.392(1) of the
 * Income-tax Act, 2025 from 1 Apr 2026, with the computation reset for the new tax year).
 *
 * HROne parity HP-3 adds, each only when present: verified proof amounts after the organisation's proof date
 * (TaxDeclarationAmounts), perquisites and income paid outside payroll with the tax / PF / PT deducted on them
 * (TaxIncomeEntries), the previous employer's PF and PT, voluntary PF and NPS lines, other income the employee
 * declares, and home-loan interest (24(b)) when the rule in force carries its limits. Statutory values still come
 * only from the rule: a head the rule has no parameter for is recorded on the basis and not counted.
 *
 * HROne parity MS-4: the previous employer's gratuity / leave-encashment exemptions are recorded on the basis through
 * PriorExemptions (verified rule limits only); they never change the monthly tax.
 *
 * Data import DI-4: months paid before going live (TaxIncomeEntries previous_salary) count like income paid outside
 * payroll plus their basic + DA and HRA in the HRA exemption; TDS / TCS declared on Form 12BAA counts as tax already
 * deducted (unless the rule in force carries `other_tds_tcs_credit: false`); unbilled pay-by-default reimbursements are
 * taxable from the organisation's bills month (ReimbursementBills).
 */
final class TaxComputer
{
    public function __construct(
        private readonly FinancialYear $fy,
        private readonly TaxDeclarationAmounts $amounts,
        private readonly TaxIncomeEntries $incomeEntries,
        private readonly ?PriorExemptions $priorExemptions = null,
    ) {}

    /** @return array{tds: float, pan_missing: bool, basis: array<string, mixed>} */
    public function monthlyTds(PayrollComputation $c, ComplianceRule $rule): array
    {
        $paid = $c->period->paymentDate();
        $fyLabel = $this->fy->label($paid);
        $declaration = StatutoryEngine::declarationFor($c->employee->id, $fyLabel);
        $regime = $declaration?->regime ?? 'new';
        $params = $rule->param($regime) ?? $rule->param('new');
        $ytd = StatutoryEngine::yearToDate($c->employee->id, $this->fy->start($paid)->toDateString(), $paid->toDateString(), $c->period->getKey());
        $remaining = $this->fy->monthsRemainingIncluding($paid); // including this month

        // HROne setup parity (PS-1): a non-taxable component exempt only in some regimes is taxable in the others.
        $thisMonth = $c->taxableEarnings() + $c->sum(fn ($l) => $l['type'] === 'earning' && ! $l['taxable'] && isset($l['exempt_in_regimes']) && $l['exempt_in_regimes'] !== [] && ! in_array($regime, $l['exempt_in_regimes'], true));
        $projected = round($ytd['taxable'] + $thisMonth * $remaining, 2);
        $previousEmployer = (float) ($declaration?->previous_employer_income ?? 0);
        $grossSalary = $projected + $previousEmployer;

        // HP-3: declared or (after the proof date) verified amounts; income outside this payroll; NPS.
        ['amounts' => $declared, 'basis' => $amountsBasis] = $this->amounts->for($declaration, $paid);
        $outside = $this->incomeEntries->totals($c->employee->id, $fyLabel);
        $classified = fn (string $classification) => (float) collect($c->lines)->where('classification', $classification)->sum('amount');
        $npsEmployer = round(($ytd['nps_employer'] ?? 0) + $classified('nps_employer') * $remaining, 2);
        $grossSalary += $outside['perquisites'] + $outside['outside_taxable'] + $npsEmployer;
        // Data import DI-4 (decision): from the organisation's bills date, pay-by-default reimbursements beyond their bills.
        $unbilled = app(ReimbursementBills::class)->unbilled($c, $paid, $remaining);
        $grossSalary += (float) ($unbilled['taxable'] ?? 0);
        if ($npsEmployer > 0) {
            $declared['80CCD2'] = (float) ($declared['80CCD2'] ?? 0) + $npsEmployer; // s.17(1)(viii) income, 80CCD(2) deduction
        }

        // HRA exemption (old regime only, s.10(13A)).
        $hraExempt = 0.0;
        $rent = (float) ($declared['HRA_RENT'] ?? 0);
        if (($params['hra_exempt'] ?? false) && $declaration && $rent > 0) {
            // Data import DI-4: months paid before PeopleOS went live count with the year's HRA and basic + DA (0 without them).
            $hraAnnual = $ytd['hra'] + collect($c->lines)->where('classification', 'hra')->sum('amount') * $remaining + $outside['outside_hra'];
            $basicAnnual = $ytd['basic'] + collect($c->lines)->whereIn('classification', ['basic', 'da'])->sum('amount') * $remaining + $outside['outside_basic'];
            $metro = (float) ($declared['METRO'] ?? 0) > 0;
            $hraExempt = max(0, min($hraAnnual, $rent - 0.10 * $basicAnnual, ($metro ? 0.50 : 0.40) * $basicAnnual));
        }

        $standard = min((float) ($params['standard_deduction'] ?? 0), max(0, $grossSalary - $hraExempt));
        $ptAnnual = $ytd['pt'] + $c->amount('PT') * $remaining + $outside['outside_pt'] + (float) ($declaration?->previousEmployer('pt') ?? 0);
        $incomeFromSalary = max(0, $grossSalary - $hraExempt - $standard - ($regime === 'old' ? $ptAnnual : 0));

        // Other heads the employee declares (s.192(2B)): other income, and home-loan interest only with the rule's limits.
        $otherIncome = (float) ($declared['OTHER_INCOME'] ?? 0);
        $housingInterest = (float) ($declared['24B'] ?? 0);
        $housePropertyLoss = 0.0;
        if ($housingInterest > 0 && isset($params['house_property_interest_limit'])) {
            $housePropertyLoss = min($housingInterest, (float) $params['house_property_interest_limit'], (float) ($params['house_property_loss_setoff_limit'] ?? PHP_FLOAT_MAX));
        }

        // Chapter VI-A: only sections the regime allows, capped by limits; PF employee share counts under 80C.
        $chapterVia = 0.0;
        $allowed = $params['allow_chapter_via'] ?? [];
        $limits = $params['limits'] ?? [];
        if (in_array('80C', $allowed, true)) {
            $declared['80C'] = ($declared['80C'] ?? 0) + $ytd['pf_employee'] + $c->amount('PF_EE') * $remaining
                + ($ytd['vpf'] ?? 0) + $c->amount('VPF') * $remaining + ($ytd['nps_employee'] ?? 0) + $classified('nps_employee') * $remaining
                + $outside['outside_pf'] + (float) ($declaration?->previousEmployer('pf') ?? 0);
        }
        // AUD-07 (R5): employer NPS (80CCD(2) / s.124) is deductible only up to the rule's share of basic + DA.
        $age = self::ageAtYearEnd($c->employee, $this->fy->end($paid));
        $basicDa = round(($ytd['basic'] ?? 0) + $classified('basic') * $remaining + $classified('da') * $remaining, 2);
        foreach ($allowed as $section) {
            $chapterVia += $this->sectionDeduction($section, (float) ($declared[$section] ?? 0), $limits, [
                'employee_id' => $c->employee->id, 'financial_year' => $fyLabel, 'verified' => $amountsBasis !== 'declared', 'age' => $age, 'basic_da' => $basicDa,
            ]);
        }

        $taxable = max(0, floor(($incomeFromSalary + $otherIncome - $housePropertyLoss - $chapterVia) / 10) * 10);
        ['tax' => $tax, 'rebate' => $rebate, 'surcharge' => $surcharge, 'cess' => $cess, 'annual_tax' => $annualTax] = $this->annualTax($rule, $regime, $taxable, $age);

        $panMissing = blank($c->employee->statutoryDetail?->pan);
        if ($panMissing && $taxable > 0) {
            $annualTax = max($annualTax, round($taxable * 0.20)); // s.206AA
        }

        // HROne parity MS-4: gratuity / leave-encashment exemptions used at the previous employer are read only through the
        // verified TDS rule's limits (PriorExemptions); monthly salary TDS exempts neither, so they are recorded on the basis
        // (remaining exemption for the payout tax, or "not counted" without a verified rule) and never change this tax.
        $priorExemptions = ($this->priorExemptions ?? app(PriorExemptions::class))->for($declaration, $paid);

        $alreadyDeducted = $ytd['tds'] + (float) ($declaration?->previous_employer_tds ?? 0) + $outside['outside_tds'];
        // Data import DI-4 (decision): TDS / TCS deducted or collected elsewhere that the employee declared (Form 12BAA) counts
        // as tax already deducted, like the previous employer's TDS and tax deducted on income outside payroll (s.192(2B) as
        // amended from October 2024, as Indian payroll suites apply it). A TDS rule version carrying
        // `other_tds_tcs_credit: false` turns it off for its period; the credit is then shown on the basis as not counted.
        $taxCredit = (float) ($outside['tax_credit'] ?? 0);
        $creditCounted = $taxCredit > 0 && $rule->param('other_tds_tcs_credit', true) !== false;
        if ($creditCounted) {
            $alreadyDeducted += $taxCredit;
        }
        $balance = max(0, $annualTax - $alreadyDeducted);
        $tds = $remaining > 0 ? round($balance / $remaining) : $balance;

        return [
            'tds' => (float) $tds,
            'pan_missing' => $panMissing && $taxable > 0,
            'basis' => [
                'rule' => $rule->label(), 'financial_year' => $fyLabel, 'payment_date' => $paid->toDateString(), 'legal_basis' => $rule->param('legal_basis'), 'regime' => $regime, 'months_remaining' => $remaining,
                'ytd_taxable' => $ytd['taxable'], 'this_month_taxable' => $thisMonth, 'projected_gross' => $grossSalary,
                'hra_exempt' => round($hraExempt, 2), 'standard_deduction' => $standard, 'chapter_via' => round($chapterVia, 2),
                'taxable_income' => $taxable, 'tax_before_rebate' => round($tax + $rebate, 2), 'rebate' => round($rebate, 2), 'surcharge' => $surcharge, 'cess' => $cess,
                'annual_tax' => $annualTax, 'already_deducted' => $alreadyDeducted,
            ] + array_filter([
                // HP-3 heads appear only when they apply, so earlier bases stay as they were.
                'amounts_basis' => $amountsBasis === 'declared' ? null : $amountsBasis,
                'perquisites' => $outside['perquisites'] ?: null,
                'outside_payroll_taxable' => $outside['outside_taxable'] ?: null,
                'outside_payroll_tds' => $outside['outside_tds'] ?: null,
                'previous_salary_months' => ($outside['previous_months'] ?? 0) ?: null,
                'reimbursement_paid' => $unbilled['paid'] ?? null,
                'reimbursement_bills' => $unbilled !== null ? $unbilled['billed'] : null,
                'reimbursement_unbilled_taxable' => $unbilled !== null ? $unbilled['taxable'] : null,
                'tax_credit_counted' => $creditCounted ? $taxCredit : null,
                'tax_credit_not_counted' => $taxCredit > 0 && ! $creditCounted ? $taxCredit : null,
                'employer_nps' => $npsEmployer ?: null,
                'other_income' => $otherIncome ?: null,
                'house_property_loss' => $housePropertyLoss ?: null,
                'house_property_not_counted' => $housingInterest > 0 && ! isset($params['house_property_interest_limit']) ? $housingInterest : null,
                'previous_exemptions' => $priorExemptions ?: null,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * The year's tax on a taxable income under a regime of the TDS rule: slab tax, the rebate (with marginal relief where
     * the regime has it), surcharge (capped in the new regime) and cess, rounded to the rupee. The one place this
     * arithmetic lives: payroll TDS (monthlyTds) and the employee's regime comparison (TaxEstimator) both call it, so
     * they can never disagree (2026-11-29 statutory audit: the comparison had left out marginal relief and surcharge).
     *
     * @return array{tax: float, rebate: float, surcharge: float, cess: float, annual_tax: float}
     */
    public function annualTax(ComplianceRule $rule, string $regime, float $taxable, ?int $age = null): array
    {
        // As monthlyTds: a rule without the regime's own figures falls back to the new regime's.
        $params = (array) ($rule->param($regime) ?? $rule->param('new') ?? []);
        $slabs = self::slabsFor($params, $age);
        $tax = $this->slabTax($slabs, $taxable);

        // Rebate u/s 87A (+ marginal relief in the new regime).
        $rebate = 0.0;
        if ($taxable <= ($params['rebate_income_limit'] ?? 0)) {
            $rebate = min($tax, (float) ($params['rebate_max'] ?? 0));
        } elseif (($params['marginal_relief'] ?? false)) {
            $excess = $taxable - $params['rebate_income_limit'];
            if ($tax > $excess) {
                $rebate = $tax - $excess;
            }
        }
        $tax = max(0, $tax - $rebate);

        $rateAt = function (float $income) use ($rule, $regime): float {
            $rate = StatutoryEngine::slab($rule->param('surcharge', []), $income);

            return $regime === 'new' ? min($rate, (float) $rule->param('surcharge_new_regime_cap', $rate)) : $rate;
        };
        $surchargeRate = $rateAt($taxable);
        $surcharge = round($tax * $surchargeRate, 2);

        // AUD-07 (R5): marginal relief on surcharge (Finance Acts, Part III "Surcharge", the provisos): crossing a surcharge
        // threshold T may not cost more in tax + surcharge than the income above T. Applies unless a rule version says
        // `surcharge_marginal_relief: false`.
        if ($surcharge > 0 && $rule->param('surcharge_marginal_relief', true) !== false) {
            $threshold = null;
            foreach ((array) $rule->param('surcharge', []) as [$upper]) {
                if ($upper !== null && $taxable > (float) $upper) {
                    $threshold = (float) $upper;
                }
            }
            if ($threshold !== null && $surchargeRate > $rateAt($threshold)) {
                $taxAtThreshold = $this->slabTax($slabs, $threshold);
                $allowed = $taxAtThreshold * (1 + $rateAt($threshold)) + ($taxable - $threshold);
                if ($tax + $surcharge > $allowed) {
                    $surcharge = round(max(0, $allowed - $tax), 2);
                }
            }
        }
        $cess = round(($tax + $surcharge) * (float) $rule->param('cess_rate', 0), 2);

        return ['tax' => $tax, 'rebate' => $rebate, 'surcharge' => $surcharge, 'cess' => $cess, 'annual_tax' => round($tax + $surcharge + $cess)];
    }

    /**
     * AUD-07 (R5): the slabs for the person's age in a regime that has age bands (the old regime: 60–79 `slabs_senior`,
     * 80 and over `slabs_super_senior`); the general slabs otherwise or when the age is not known.
     *
     * @param  array<string, mixed>  $params
     */
    public static function slabsFor(array $params, ?int $age): array
    {
        return match (true) {
            $age !== null && $age >= 80 && isset($params['slabs_super_senior']) => $params['slabs_super_senior'],
            $age !== null && $age >= 60 && isset($params['slabs_senior']) => $params['slabs_senior'],
            default => $params['slabs'] ?? [],
        };
    }

    /** The age reached by the end of the tax year (a resident is "60 or more at any time during the year"), or null. */
    public static function ageAtYearEnd(?Employee $employee, CarbonInterface $yearEnd): ?int
    {
        $born = $employee?->person?->date_of_birth;

        return $born === null ? null : (int) $born->diffInYears($yearEnd);
    }

    /**
     * A Chapter VI-A deduction under the regime's limits (AUD-07, R5). A plain number caps the section. Structured limits:
     * - 80D: `self_family` / `self_family_senior` and `parents` / `parents_senior` (₹25,000 / ₹50,000 each; s.80D,
     *   s.126), the preventive check-up within them up to `checkup`; worked out from the declared (or verified) items —
     *   a declaration without items counts all of it under self and family;
     * - `80CCD2_rate`: employer NPS up to that share of basic + DA (10% / 14%; s.80CCD(2), s.124).
     *
     * @param  array<string, mixed>  $limits
     * @param  array{employee_id: int, financial_year: string, verified: bool, age: ?int, basic_da: float}  $context
     */
    public function sectionDeduction(string $section, float $amount, array $limits, array $context): float
    {
        if ($amount <= 0) {
            return 0.0;
        }
        if ($section === '80CCD2' && isset($limits['80CCD2_rate'])) {
            return round(min($amount, max(0, $context['basic_da']) * (float) $limits['80CCD2_rate']), 2);
        }
        $limit = $limits[$section] ?? null;
        if ($limit === null) {
            return $amount;
        }
        if (! is_array($limit)) {
            return min($amount, (float) $limit);
        }
        if ($section !== '80D') {
            return min($amount, (float) array_sum(array_filter($limit, 'is_numeric')));
        }

        $items = TdsEmployeeInvestment::query()->where('employee_id', $context['employee_id'])->where('financial_year', $context['financial_year'])
            ->where('section', '80D')->whereNotNull('item_key')
            ->when($context['verified'], fn ($q) => $q->where('proof_status', 'verified'))->get()
            // Item keys are stored as "80D.self_family" (InvestmentCatalogue section.item).
            ->groupBy(fn ($r) => str_contains((string) $r->item_key, '.') ? substr((string) $r->item_key, strrpos((string) $r->item_key, '.') + 1) : (string) $r->item_key)
            ->map(fn ($rows) => (float) $rows->sum(fn ($r) => (float) ($context['verified'] ? $r->proof_amount : $r->declared_amount)));
        $senior = ($context['age'] ?? 0) >= 60;
        $selfLimit = (float) ($senior ? ($limit['self_family_senior'] ?? $limit['self_family'] ?? 0) : ($limit['self_family'] ?? 0));
        if ($items->isEmpty()) {
            return min($amount, $selfLimit);
        }
        // Medical bills of uninsured senior-citizen parents mean the parents are senior citizens.
        $parentsSenior = ($items['senior_parents_medical'] ?? 0) > 0;
        $parentsLimit = (float) ($parentsSenior ? ($limit['parents_senior'] ?? $limit['parents'] ?? 0) : ($limit['parents'] ?? 0));
        $checkup = min((float) ($items['checkup'] ?? 0), (float) ($limit['checkup'] ?? PHP_FLOAT_MAX));
        $self = (float) ($items['self_family'] ?? 0);
        $selfRoom = max(0, $selfLimit - $self);
        $checkupSelf = min($checkup, $selfRoom);
        $parents = (float) ($items['parents'] ?? 0) + (float) ($items['senior_parents_medical'] ?? 0) + ($checkup - $checkupSelf);

        return round(min($self + $checkupSelf, $selfLimit) + min($parents, $parentsLimit), 2);
    }

    /** @param  array<int, array{0: float|null, 1: float}>  $slabs */
    public function slabTax(array $slabs, float $income): float
    {
        $tax = 0.0;
        $lower = 0.0;

        foreach ($slabs as [$upper, $rate]) {
            if ($income <= $lower) {
                break;
            }
            $portion = ($upper === null ? $income : min($income, $upper)) - $lower;
            $tax += $portion * $rate;
            $lower = $upper ?? $income;
        }

        return round($tax, 2);
    }
}
