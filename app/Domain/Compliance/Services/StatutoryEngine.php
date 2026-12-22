<?php

namespace App\Domain\Compliance\Services;

use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\EmployeeTaxDeclaration;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\Compliance\Support\StatutoryContext;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Enterprise\Services\CountryPacks;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Services\PayrollComputation;
use App\Domain\Payroll\Support\CodeWages;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use WeakMap;

/**
 * Protected statutory logic (§32, §101): EPF, ESI, professional tax, LWF and TDS. Parameters come
 * from versioned ComplianceRules; applicability from the company profile and the employee's
 * statutory detail. Tenants configure applicability, never the rules.
 */
final class StatutoryEngine
{
    /** @var WeakMap<PayrollComputation, StatutoryContext> one resolution per computation */
    private WeakMap $resolved;

    public function __construct(
        private readonly ComplianceRules $rules,
        private readonly TaxComputer $tax,
        private readonly StatutoryContexts $contexts,
        private readonly StatutoryOverrides $overrides,
        private readonly PfOptions $pfOptions,
        private readonly StateLevies $levies,
    ) {
        $this->resolved = new WeakMap;
    }

    public function context(PayrollComputation $c): StatutoryContext
    {
        return $this->resolved[$c] ??= $this->contexts->for($c->employee, $c->period);
    }

    public function apply(PayrollComputation $c): void
    {
        // Phase 5: Employee → establishment (period end) → state → profiles. Recorded on the entry.
        $context = $this->context($c);
        $c->inputs['statutory_context'] = $context->toArray();
        $detail = $c->employee->statutoryDetail;
        $on = $c->period->end_date;
        $jurisdiction = $context->jurisdiction();

        if (app(CountryPacks::class)->statutoryEngine($jurisdiction) !== 'india') {
            $this->applyGeneric($c, $context, $jurisdiction);

            return;
        }

        // AUD-01 (R2): the wage definition PF, ESI and the gratuity provision read is gated and recorded like any rule.
        if (CodeWages::inForce($on)) {
            $this->consultIfAny($c, CodeWages::RULE, $on);
        }

        // --- EPF -----------------------------------------------------------------------------
        if ($context->applies('EPF') && ($detail?->pf_applicable ?? true) && ($rule = $this->rule($c, 'EPF', $on))) {
            $wages = $c->pfWages();
            // HROne parity PY-15: the employee's own wage basis, when set, replaces the establishment's.
            $pfOption = $this->pfOptions->for($c->employee->id, $on);
            $restrict = $this->restrictPf($c, $context);
            // D64 (2026-12-16): a version that takes effect inside the period and says `change_within_month: split_by_days`
            // splits the month: each part on its own version's ceilings, on day-proportionate wages (EPFO wage-ceiling FAQs
            // Q7–Q9 for September 2026). Otherwise one part, the version on the period's last day — as before.
            $base = $epsBase = $edliBase = $employeeRaw = $employerRaw = $epsRaw = $edliRaw = $adminRaw = 0.0;
            $parts = $this->pfParts($c, $rule);
            foreach ($parts as $part) {
                [$r, $share] = [$part['rule'], $part['share']];
                $full = $restrict ? min($wages, (float) $r->param('wage_ceiling')) : $wages;
                $b = $full * $share;
                $e = min($full, (float) $r->param('eps_wage_ceiling')) * $share;
                $d = min($wages, (float) $r->param('edli_wage_ceiling')) * $share;
                [$base, $epsBase, $edliBase] = [$base + $b, $epsBase + $e, $edliBase + $d];
                $employeeRaw += $b * (float) $r->param('employee_rate');
                $employerRaw += $b * (float) $r->param('employer_rate');
                $epsRaw += $e * (float) $r->param('eps_rate');
                $edliRaw += $d * (float) $r->param('edli_rate');
                $adminRaw += $b * (float) $r->param('admin_rate');
            }
            $base = count($parts) > 1 ? round($base, 2) : $base; // the period-end version's rounding and admin scope
            $employee = $this->round($employeeRaw, $rule);
            $employer = $this->round($employerRaw, $rule);
            $eps = $this->round($epsRaw, $rule);
            // AUD-04 (R3): the administration charge's minimum is per establishment (₹500 a month with a contributing
            // member, ₹75 without — EPFO; applied on the challan, PfChallan) when the rule says so; earlier versions kept a
            // per-employee floor, as their months were worked out.
            $perEstablishment = $rule->param('admin_minimum_scope') === 'establishment';
            $admin = $this->round($edliRaw, $rule) + $this->round($adminRaw, $rule);
            $admin = $perEstablishment ? $admin : max($admin, $base > 0 ? (float) $rule->param('admin_minimum', 0) : 0);

            if ($base > 0) {
                // Owner, 2026-11-28: PF wages under the Labour Codes from 21 Nov 2025 (PayrollComputation::pfWages).
                $basis = [...$this->ruleRef($rule), 'wages' => $wages, 'base' => $base, 'wage_definition' => CodeWages::inForce($on) ? 'code_wages' : 'pf_components', 'establishment_id' => $context->establishment?->getKey()];
                // The ECR's EPS and EDLI wages as worked out here (EpfReturns, PfChallan), so a split month files as computed.
                $basis += ['eps_wages' => round($epsBase, 2), 'edli_wages' => round($edliBase, 2)];
                if (count($parts) > 1 || ! $parts[0]['rule']->is($rule)) {
                    $basis['split'] = array_map(fn (array $p) => ['rule' => $p['rule']->label(), 'rule_id' => $p['rule']->getKey(), 'from' => $p['from'], 'to' => $p['to'], 'days' => $p['days'], 'of_days' => $p['of_days']], $parts);
                }
                $c->addLine('PF_EE', 'Provident fund (employee)', 'deduction', $employee, ['classification' => 'pf_employee', 'basis' => $basis + ['rate' => $rule->param('employee_rate')], 'sort_order' => 500]);
                $c->addLine('PF_ER', 'Provident fund (employer)', 'employer_contribution', $employer, ['classification' => 'pf_employer', 'basis' => $basis + ['eps' => $eps, 'epf' => round($employer - $eps, 2)], 'sort_order' => 700]);
                $c->addLine('PF_ADMIN', 'PF admin & EDLI charges', 'employer_contribution', $admin, ['classification' => 'pf_employer', 'basis' => $basis, 'sort_order' => 701]);

                // Voluntary PF: the employee's own choice on top of the statutory share; it counts under 80C.
                $vpf = match ($pfOption?->vpf_mode) {
                    'percent' => round($wages * (float) $pfOption->vpf_value / 100, 2),
                    'amount' => (float) $pfOption->vpf_value,
                    default => 0.0,
                };
                if ($vpf > 0) {
                    $c->addLine('VPF', 'Voluntary provident fund', 'deduction', $vpf, ['classification' => 'other_deduction', 'basis' => ['pf_option_id' => $pfOption->id, 'mode' => $pfOption->vpf_mode, 'value' => (float) $pfOption->vpf_value, 'wages' => $wages], 'sort_order' => 501]);
                }
            }
        }

        // --- ESI -----------------------------------------------------------------------------
        if ($context->applies('ESI') && ($detail?->esic_applicable ?? true) && ($rule = $this->rule($c, 'ESI', $on))) {
            // HROne setup parity (PS-1): a component may count for the ESI ceiling check without being ESI wages, or the reverse.
            $countsForCeiling = fn (array $l): bool => (bool) ($l['esi_eligibility_wages'] ?? $l['esi_applicable']);
            $countsAsWages = fn (array $l): bool => (bool) $l['esi_applicable'];
            // Owner, 2026-11-28: from 21 Nov 2025 coverage (₹21,000) and contributions are on wages as the Code defines them
            // (basic + DA + retaining allowance, the rest above half of the total added back), not on gross (CodeWages).
            $code = CodeWages::inForce($on);
            $fullMonth = $code ? $c->codeWages($countsForCeiling, true)
                : collect($c->lines)->filter(fn ($l) => $l['type'] === 'earning' && $countsForCeiling($l))->sum(fn ($l) => $l['basis']['full_month'] ?? $l['amount']);
            $wages = $code ? $c->codeWages($countsAsWages) : $c->esiWages();

            // 2026-11-29 statutory audit (AUD-02, owner-approved R1), each from the rule version when it carries it:
            // - a person with disability is covered up to `disability_wage_ceiling` (₹25,000; S.O. 6339(E));
            // - once covered in a contribution period, the employee stays covered to its end (`continue_to_period_end`;
            //   MoLE FAQ 124), read from the finalised months of the period;
            // - no employee share at an average daily wage up to `employee_exempt_daily_average_wage` (₹176; S.O.
            //   6338(E)), the daily wage being the full-month rate ÷ `daily_wage_divisor` (26; SS (Central) Rules
            //   r.2(1)(h)); the employer's share is still paid;
            // - for a person with disability, no employer share for `disability_employer_relief_years` from the date ESIC's
            //   relief starts (SS (Central) Rules r.19(2)–(3)), borne by the Central Government.
            $pwd = (bool) $detail?->isPersonWithDisability($on);
            $ceiling = (float) ($pwd && is_numeric($rule->param('disability_wage_ceiling')) ? $rule->param('disability_wage_ceiling') : $rule->param('wage_ceiling'));
            $within = $fullMonth > 0 && $fullMonth <= $ceiling;
            $continued = ! $within && $wages > 0 && $rule->param('continue_to_period_end') ? $this->esiCoveredEarlier($c, $rule) : null;

            if ($within || $continued !== null) {
                $basis = [...$this->ruleRef($rule), 'wages' => $wages, 'eligibility_wages' => round($fullMonth, 2), 'wage_ceiling' => $ceiling, 'wage_definition' => $code ? 'code_wages' : 'esi_components', 'establishment_id' => $context->establishment?->getKey()]
                    + array_filter(['person_with_disability' => $pwd ?: null, 'continued_from' => $continued]);
                $threshold = $rule->param('employee_exempt_daily_average_wage');
                $divisor = (float) $rule->param('daily_wage_divisor', 26);
                $daily = $divisor > 0 ? round($fullMonth / $divisor, 2) : null;
                $exempt = is_numeric($threshold) && $daily !== null && $daily <= (float) $threshold;
                if (is_numeric($threshold)) {
                    $basis += ['average_daily_wage' => $daily, 'employee_exempt' => $exempt];
                }
                $employer = $this->round($wages * $rule->param('employer_rate'), $rule);
                $years = (int) $rule->param('disability_employer_relief_years', 0);
                $reliefFrom = $detail?->esi_relief_from;
                $relief = $pwd && $years > 0 && $reliefFrom !== null && $reliefFrom->toDateString() <= $on->toDateString() && $on->toDateString() < $reliefFrom->copy()->addYears($years)->toDateString();
                // The employee line stays (at nil when exempt) so the wages reach the ESI return.
                $c->addLine('ESI_EE', 'ESI (employee)', 'deduction', $exempt ? 0.0 : $this->round($wages * $rule->param('employee_rate'), $rule), ['classification' => 'esi_employee', 'basis' => $basis, 'sort_order' => 510]);
                $c->addLine('ESI_ER', 'ESI (employer)', 'employer_contribution', $relief ? 0.0 : $employer, ['classification' => 'esi_employer', 'sort_order' => 710,
                    'basis' => $basis + ($relief ? ['employer_relief' => ['borne_by_central_government' => $employer, 'from' => $reliefFrom->toDateString(), 'years' => $years]] : [])]);
                $c->inputs['esi_coverage'] = ['covered' => true, 'wage_ceiling' => $ceiling] + array_filter(['continued_from' => $continued]);
            } else {
                $c->inputs['esi_not_covered'] = ['eligibility_wages' => round((float) $fullMonth, 2), 'wage_ceiling' => $ceiling, 'wage_definition' => $code ? 'code_wages' : 'esi_components']
                    + array_filter(['person_with_disability' => $pwd ?: null]);
            }
        }

        // --- Professional tax ----------------------------------------------------------------
        $ptState = $context->ptState;
        $ptOn = $context->applies('PT') && ($detail?->pt_applicable ?? true);

        if ($ptOn && ! $ptState) {
            $c->exception('statutory_state_missing', 'Professional tax applies but no state is known for the employee\'s establishment.', ComplianceRules::enforced());
        }

        // Owner, 2026-11-28: a state that levies no professional tax (Delhi, Haryana, Uttar Pradesh, …) is "not applicable",
        // never a missing rule.
        if ($ptOn && $ptState && $this->levies->pt($ptState, $on) === false) {
            $c->inputs['statutory_not_levied']['PT'] = $ptState;
        } elseif ($ptOn && $ptState && ($rule = $this->rule($c, 'PT', $on, $ptState))) {
            $gross = $c->ptWages(); // HROne setup parity (PS-1): PT wages (part of gross unless flagged otherwise)
            $pt = self::professionalTax($rule->parameters ?? [], $gross, (int) $c->period->month, $c->employee->person?->gender, $detail?->tax_regime, $c->employee->person?->date_of_birth, $on);

            if ($pt['amount'] > 0) {
                $c->addLine('PT', 'Professional tax', 'deduction', $pt['amount'], ['classification' => 'pt', 'basis' => [...$this->ruleRef($rule), 'state' => $ptState, 'state_source' => $context->ptStateSource, 'gross' => $gross, 'establishment_id' => $context->establishment?->getKey()] + $pt['basis'], 'sort_order' => 520]);
            }
        }

        // --- Labour welfare fund -------------------------------------------------------------
        $lwfState = $context->lwfState;
        $lwfOn = $context->applies('LWF') && ($detail?->lwf_applicable ?? true) && $lwfState;

        if ($lwfOn && $this->levies->lwf($lwfState, $on) === false) {
            $c->inputs['statutory_not_levied']['LWF'] = $lwfState;
        } elseif ($lwfOn && ($rule = $this->rule($c, 'LWF', $on, $lwfState)) && ($lwf = self::labourWelfareFund($rule->parameters ?? [], $c->lwfWages(), (int) $c->period->month)) !== null) {
            $basis = [...$this->ruleRef($rule), 'state' => $lwfState, 'establishment_id' => $context->establishment?->getKey()] + $lwf['basis'];
            $c->addLine('LWF_EE', 'Labour welfare fund (employee)', 'deduction', $lwf['employee'], ['classification' => 'lwf_employee', 'basis' => $basis, 'sort_order' => 530]);
            $c->addLine('LWF_ER', 'Labour welfare fund (employer)', 'employer_contribution', $lwf['employer'], ['classification' => 'lwf_employer', 'basis' => $basis, 'sort_order' => 720]);
        }

        // HROne parity PY-14: audited overrides of the lines above, before TDS reads PF and PT.
        $this->overrides->apply($c, except: ['TDS']);

        // --- Income tax (TDS) ----------------------------------------------------------------
        // Phase 7: salary TDS follows the payment date, not the earning month.
        if ($context->applies('TDS') && ($rule = $this->rule($c, 'TDS', $c->period->paymentDate()))) {
            $result = $this->tax->monthlyTds($c, $rule);

            if ($result['pan_missing']) {
                $c->exception('no_pan', 'PAN not on file; tax deducted at the higher rate (s.206AA).');
            }

            if ($result['tds'] > 0) {
                $c->addLine('TDS', 'Income tax (TDS)', 'deduction', $result['tds'], ['classification' => 'tds', 'basis' => [...$this->ruleRef($rule), ...$result['basis']], 'sort_order' => 540]);
            }
            // Phase 7 §12: the tax basis carries its rule reference even when nothing is deducted.
            $c->inputs['tax'] = [...$this->ruleRef($rule), ...$result['basis']];
        }
        $this->overrides->apply($c, only: ['TDS']);
    }

    /**
     * Generic country engine (§96): social security `SS` (employee / employer rates on gross within a floor
     * and ceiling) when the profile has social security on, and income tax `TAX` (annual slabs on
     * gross × 12 less standard deduction, spread monthly) when the profile has tax on. Rules come from
     * database/data/compliance/<jurisdiction>.php.
     */
    private function applyGeneric(PayrollComputation $c, StatutoryContext $context, string $jurisdiction): void
    {
        $on = $c->period->end_date;
        $gross = $c->gross();

        // Release programme: HumIQ holds no statutory rule for this jurisdiction (no verified, or even draft, source),
        // so its taxes and contributions cannot be computed. Under enforcement (always in production) the employee's pay is
        // blocked instead of finalised with no deductions, whatever the company's applicability switches say.
        if (! app(ComplianceRules::class)->covers($jurisdiction)) {
            $c->exception('statutory_jurisdiction_unsupported', "HumIQ holds no statutory rules for {$jurisdiction}: its taxes and contributions are not calculated.", ComplianceRules::enforced());
        }

        if ($context->applies('EPF') && $gross > 0 && ($rule = $this->rule($c, 'SS', $on, null, $jurisdiction))) {
            $base = min(max($gross, (float) $rule->param('wage_floor', 0)), (float) ($rule->param('wage_ceiling') ?? $gross));
            $basis = [...$this->ruleRef($rule), 'jurisdiction' => $jurisdiction, 'base' => $base];
            $c->addLine('SS_EE', 'Social security (employee)', 'deduction', $this->round($base * (float) $rule->param('employee_rate', 0), $rule), ['classification' => 'other_deduction', 'basis' => $basis, 'sort_order' => 500]);
            $c->addLine('SS_ER', 'Social security (employer)', 'employer_contribution', $this->round($base * (float) $rule->param('employer_rate', 0), $rule), ['classification' => 'other', 'basis' => $basis, 'sort_order' => 700]);
        }

        if ($context->applies('TDS') && $gross > 0 && ($rule = $this->rule($c, 'TAX', $on, null, $jurisdiction))) {
            $annual = max(0, $c->taxableEarnings() * 12 - (float) $rule->param('standard_deduction', 0));
            $tax = $this->tax->slabTax($rule->param('slabs', []), $annual);
            $monthly = round($tax / 12, 2);
            if ($monthly > 0) {
                $c->addLine('TAX', 'Income tax', 'deduction', $monthly, ['classification' => 'tds', 'basis' => [...$this->ruleRef($rule), 'jurisdiction' => $jurisdiction, 'annual_taxable' => $annual, 'annual_tax' => $tax], 'sort_order' => 540]);
            }
        }
    }

    /**
     * The month the employee's ESI coverage in this contribution period began ("YYYY-MM"), when a finalised earlier month
     * of the same period covered them; null when none did (AUD-02, R1: coverage continues to the end of the period).
     */
    private function esiCoveredEarlier(PayrollComputation $c, ComplianceRule $rule): ?string
    {
        $month = (int) $c->period->month;
        $year = (int) $c->period->year;
        $start = null;
        foreach ((array) $rule->param('contribution_periods', []) as [$from, $to]) {
            [$from, $to] = [(int) $from, (int) $to];
            $inside = $from <= $to ? ($month >= $from && $month <= $to) : ($month >= $from || $month <= $to);
            if ($inside) {
                $start = [$from <= $to || $month >= $from ? $year : $year - 1, $from];
                break;
            }
        }
        if ($start === null || [$year, $month] === $start) {
            return null;
        }
        $from = $start[0] * 100 + $start[1];
        $before = $year * 100 + $month;

        $earlier = PayrollEntry::query()->with('lines', 'run.period')
            ->where('employee_id', $c->employee->id)
            ->whereHas('run', fn ($q) => $q->whereIn('status', ['finalized', 'paid']))
            ->whereHas('run.period', fn ($q) => $q->whereRaw('(year * 100 + month) >= ?', [$from])->whereRaw('(year * 100 + month) < ?', [$before]))
            ->get()
            ->filter(fn (PayrollEntry $e) => ($e->inputs['esi_coverage']['covered'] ?? false) || $e->lines->contains('code', 'ESI_EE') || $e->lines->contains('code', 'ESI_ER'))
            ->sortBy(fn (PayrollEntry $e) => $e->run->period->year * 100 + $e->run->period->month)
            ->first();

        return $earlier === null ? null : sprintf('%04d-%02d', $earlier->run->period->year, $earlier->run->period->month);
    }

    /** Employer PF on the full-month PF wages so far; used by CTC-balancing formulas (`pf_employer`). */
    public function estimateEmployerPf(PayrollComputation $c, float $pfWagesFullMonth): float
    {
        if (! $this->pfApplies($c)) {
            return 0.0;
        }

        return $this->employerPfOn($pfWagesFullMonth, $c->period->end_date, $this->restrictPf($c, $this->context($c)));
    }

    /** Whether Indian PF applies to the computation's employee (the company or establishment, and the employee). */
    public function pfApplies(PayrollComputation $c): bool
    {
        return self::schemeApplies('EPF', $this->context($c), $c->employee->statutoryDetail);
    }

    /** Whether Indian ESI applies to the computation's employee (the company or establishment, and the employee); coverage is by wages. */
    public function esiApplies(PayrollComputation $c): bool
    {
        return self::schemeApplies('ESI', $this->context($c), $c->employee->statutoryDetail);
    }

    /** The employee's own switch for each Indian scheme the company pays for (null = applies). */
    private const EMPLOYEE_SWITCH = ['EPF' => 'pf_applicable', 'ESI' => 'esic_applicable', 'LWF' => 'lwf_applicable'];

    /** Whether apply() works out an Indian scheme (EPF, ESI, LWF) for an employee: the country, the company or establishment, the employee. */
    public static function schemeApplies(string $scheme, StatutoryContext $context, ?EmployeeStatutoryDetail $detail): bool
    {
        return $context->applies($scheme) && ($detail?->getAttribute(self::EMPLOYEE_SWITCH[$scheme]) ?? true)
            && app(CountryPacks::class)->statutoryEngine($context->jurisdiction()) === 'india';
    }

    /**
     * 2026-12-07 (owner: employer ESI inside CTC, `esi_employer`): a full month's ESI under the rule in force on a date, as
     * apply() works it — covered when the eligibility wages are within the ceiling (the disability ceiling for a person
     * with disability), no employee share at an average daily wage within the exemption, no employer share in the years of
     * the disability relief. With $assumeCovered the ceiling is not tested: a structure that holds employer ESI inside CTC
     * settles it on the wages it leaves, then tests them. Null without an ESI rule.
     *
     * @return array{eligibility_wages: float, wages: float, wage_ceiling: float, covered: bool, employee_rate: float, employer_rate: float, employee: float, employer: float, employee_exempt: bool, employer_relief: bool}|null
     */
    public function esiOn(float $eligibilityWages, float $wages, CarbonInterface|string $on, bool $disability = false, CarbonInterface|string|null $reliefFrom = null, bool $assumeCovered = false): ?array
    {
        if (! ($rule = $this->rules->resolve('ESI', $on))) {
            return null;
        }
        $day = Carbon::parse($on)->toDateString();
        $ceiling = (float) ($disability && is_numeric($rule->param('disability_wage_ceiling')) ? $rule->param('disability_wage_ceiling') : $rule->param('wage_ceiling'));
        $covered = $assumeCovered ? $wages > 0 : $eligibilityWages > 0 && $eligibilityWages <= $ceiling;
        $threshold = $rule->param('employee_exempt_daily_average_wage');
        $divisor = (float) $rule->param('daily_wage_divisor', 26);
        $exempt = is_numeric($threshold) && $divisor > 0 && round($eligibilityWages / $divisor, 2) <= (float) $threshold;
        $years = (int) $rule->param('disability_employer_relief_years', 0);
        $from = $reliefFrom !== null ? Carbon::parse($reliefFrom) : null;
        $relief = $disability && $years > 0 && $from !== null && $from->toDateString() <= $day && $day < $from->copy()->addYears($years)->toDateString();

        return ['eligibility_wages' => round($eligibilityWages, 2), 'wages' => round($wages, 2), 'wage_ceiling' => $ceiling, 'covered' => $covered,
            'employee_rate' => (float) $rule->param('employee_rate'), 'employer_rate' => (float) $rule->param('employer_rate'),
            'employee' => $covered && ! $exempt ? $this->round($wages * $rule->param('employee_rate'), $rule) : 0.0,
            'employer' => $covered && ! $relief ? $this->round($wages * $rule->param('employer_rate'), $rule) : 0.0,
            'employee_exempt' => $exempt, 'employer_relief' => $relief];
    }

    /**
     * D64 (statutory closure 2026-12-16): the parts of the period PF is worked out in. One part — the version in force on
     * the period's last day, for the whole period — unless that version takes effect after the period's first day and its
     * `change_within_month` is `split_by_days`: then the days before it go on the version in force the day before, the
     * rest on it, each its share of the days the employee was eligible for pay in the period (EPFO wage-ceiling FAQs Q7:
     * 1–16 Sep 2026 at ₹15,000 × 16/30, 17–30 Sep at ₹25,000 × 14/30). A joiner from the change, or a leaver before it,
     * has one part on the version of the days worked. The earlier version passes the same gate as any rule the month uses.
     *
     * @return list<array{rule: ComplianceRule, share: float, from: string, to: string, days: int, of_days: int}>
     */
    private function pfParts(PayrollComputation $c, ComplianceRule $rule): array
    {
        $periodStart = $c->period->start_date->copy()->startOfDay();
        $periodEnd = $c->period->end_date->copy()->startOfDay();
        $whole = fn (ComplianceRule $r, CarbonInterface $from, CarbonInterface $to) => [['rule' => $r, 'share' => 1.0, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => (int) $from->diffInDays($to, true) + 1, 'of_days' => (int) $from->diffInDays($to, true) + 1]];
        $change = $rule->effective_from?->copy()->startOfDay();

        if ($rule->param('change_within_month') !== 'split_by_days' || $change === null || $change->lte($periodStart) || $change->gt($periodEnd)) {
            return $whole($rule, $periodStart, $periodEnd);
        }
        $dayBefore = $change->copy()->subDay();
        $earlier = $this->rules->resolve('EPF', $dayBefore);
        // The days the employee was eligible for pay (PayrollCalculator: joining / exit), within the period.
        $start = Carbon::parse($c->inputs['eligible_from'] ?? $periodStart)->startOfDay()->max($periodStart);
        $end = Carbon::parse($c->inputs['eligible_to'] ?? $periodEnd)->startOfDay()->min($periodEnd);
        if ($earlier === null || $earlier->is($rule) || $end->lt($start) || $change->lte($start)) {
            return $whole($rule, $start->lte($end) ? $start : $periodStart, $start->lte($end) ? $end : $periodEnd);
        }
        $this->consult($c, $earlier, $dayBefore);
        if ($change->gt($end)) {
            return $whole($earlier, $start, $end);
        }
        $of = (int) $start->diffInDays($end, true) + 1;
        $before = (int) $start->diffInDays($change, true);

        return [
            ['rule' => $earlier, 'share' => $before / $of, 'from' => $start->toDateString(), 'to' => $dayBefore->toDateString(), 'days' => $before, 'of_days' => $of],
            ['rule' => $rule, 'share' => ($of - $before) / $of, 'from' => $change->toDateString(), 'to' => $end->toDateString(), 'days' => $of - $before, 'of_days' => $of],
        ];
    }

    /** Whether PF stops at the wage ceiling: the employee's own wage basis (HROne parity PY-15), else the establishment's. */
    private function restrictPf(PayrollComputation $c, StatutoryContext $context): bool
    {
        return match ($this->pfOptions->for($c->employee->id, $c->period->end_date)?->wage_basis) {
            'ceiling' => true, 'actual' => false, default => $context->restrictPfToCeiling(),
        };
    }

    /** Employer PF on a month's PF wages under the EPF rule in force on a date (0 without one); the structure preview's `pf_employer`. */
    public function employerPfOn(float $pfWagesFullMonth, CarbonInterface|string $on, bool $restrictToCeiling): float
    {
        if (! ($rule = $this->rules->resolve('EPF', $on))) {
            return 0.0;
        }

        $base = $restrictToCeiling ? min($pfWagesFullMonth, (float) $rule->param('wage_ceiling')) : $pfWagesFullMonth;

        return $this->round($base * $rule->param('employer_rate'), $rule);
    }

    /**
     * The PF administration and EDLI charges on a month's PF wages under the EPF rule in force on a date, as apply() posts them
     * (the PF_ADMIN line); 0 without a rule or wages.
     */
    public function pfChargesOn(float $pfWagesFullMonth, CarbonInterface|string $on, bool $restrictToCeiling): float
    {
        if ($pfWagesFullMonth <= 0 || ! ($rule = $this->rules->resolve('EPF', $on))) {
            return 0.0;
        }

        $base = $restrictToCeiling ? min($pfWagesFullMonth, (float) $rule->param('wage_ceiling')) : $pfWagesFullMonth;
        $charges = $this->round(min($pfWagesFullMonth, (float) $rule->param('edli_wage_ceiling')) * (float) $rule->param('edli_rate'), $rule)
            + $this->round($base * (float) $rule->param('admin_rate'), $rule);

        return $rule->param('admin_minimum_scope') === 'establishment' ? $charges : max($charges, (float) $rule->param('admin_minimum', 0));
    }

    /**
     * The monthly gratuity provision rate under the GRATUITY rule in force on a date (15/26 of a month's wages for each
     * year of service, set aside a twelfth a month: 15/26/12 ≈ 4.81%), or null without a rule.
     */
    public function gratuityRateOn(CarbonInterface|string $on): ?float
    {
        $rate = $this->rules->resolve('GRATUITY', $on)?->param('rate');

        return is_numeric($rate) && (float) $rate > 0 ? (float) $rate : null;
    }

    /** The BONUS rule in force on a date, by which a structure that has the statutory bonus in the CTC sets it aside; null without one. */
    public function bonusRuleOn(CarbonInterface|string $on): ?ComplianceRule
    {
        return $this->rules->resolve('BONUS', $on);
    }

    /**
     * Owner, 2026-12-20 ("everything would be part of ctc"): from this day all the company pays by law for an employee is part
     * of the CTC, never over it — PF, the PF administration and EDLI charges, ESI and its share of the labour welfare fund.
     * Months that ended before it were paid with the charges, the fund and (unless the structure took it out) ESI on top of
     * the CTC; they stay as they were, also when a back-dated change works them out again (SalaryArrears). Owner, 2026-12-22:
     * from April 2026, the start of the financial year (it was December 2026). A structure version can still have the PF
     * charges over the CTC (`pf_charges_in_ctc`).
     */
    public const EMPLOYER_IN_CTC_FROM = '2026-04-01';

    /** Whether all the company pays by law is part of the CTC in the month of a date. */
    public static function employerInCtc(CarbonInterface|string $on): bool
    {
        return Carbon::parse($on)->toDateString() >= self::EMPLOYER_IN_CTC_FROM;
    }

    /** The state whose labour welfare fund applies to an employee, as apply() decides it; null when none does. */
    public static function lwfStateFor(StatutoryContext $context, ?EmployeeStatutoryDetail $detail): ?string
    {
        return filled($context->lwfState) && self::schemeApplies('LWF', $context, $detail) ? $context->lwfState : null;
    }

    /** The same for the computation's employee. */
    public function lwfState(PayrollComputation $c): ?string
    {
        return self::lwfStateFor($this->context($c), $c->employee->statutoryDetail);
    }

    /**
     * The company's share of a state's labour welfare fund for a whole year on a full month's LWF wages, under the rule in
     * force on a date: what the CTC holds of it (StructureFormulas sets a twelfth aside each month). 0 before
     * EMPLOYER_IN_CTC_FROM, without a state, where the state has no fund, and without a rule version.
     */
    public function employerLwfForYear(?string $state, float $lwfWagesFullMonth, CarbonInterface|string $on): float
    {
        if (blank($state) || ! self::employerInCtc($on) || $this->levies->lwf($state, $on) === false || ! ($rule = $this->rules->resolve('LWF', $on, $state))) {
            return 0.0;
        }

        return round(array_sum(array_map(fn (int $month) => self::labourWelfareFund($rule->parameters ?? [], $lwfWagesFullMonth, $month)['employer'] ?? 0.0, range(1, 12))), 2);
    }

    /** Whether PF for the computation stops at the wage ceiling (the employee's own wage basis, else the establishment's). */
    public function restrictsPf(PayrollComputation $c): bool
    {
        return $this->restrictPf($c, $this->context($c));
    }

    /**
     * Full-month PF and ESI for an employee covered by both, under the rules in force on a date, with
     * apply()'s ceilings and rounding: the formula guide's worked example. Null for a scheme without a rule.
     *
     * @return array{pf: ?array{wages: float, base: float, wage_ceiling: float, employee_rate: float, employer_rate: float, employee: float, employer: float}, esi: ?array{wages: float, wage_ceiling: float, employee_rate: float, covered: bool, employee: float}}
     */
    public function contributionsOn(float $pfWagesFullMonth, float $esiWagesFullMonth, CarbonInterface|string $on, bool $restrictToCeiling): array
    {
        $pf = null;
        if ($rule = $this->rules->resolve('EPF', $on)) {
            $base = $restrictToCeiling ? min($pfWagesFullMonth, (float) $rule->param('wage_ceiling')) : $pfWagesFullMonth;
            $pf = ['wages' => $pfWagesFullMonth, 'base' => $base, 'wage_ceiling' => (float) $rule->param('wage_ceiling'), 'employee_rate' => (float) $rule->param('employee_rate'),
                'employer_rate' => (float) $rule->param('employer_rate'), 'employee' => $this->round($base * $rule->param('employee_rate'), $rule), 'employer' => $this->round($base * $rule->param('employer_rate'), $rule)];
        }

        $esi = null;
        if ($rule = $this->rules->resolve('ESI', $on)) {
            $covered = $esiWagesFullMonth > 0 && $esiWagesFullMonth <= (float) $rule->param('wage_ceiling');
            // As apply(): no employee share at an average daily wage within the rule's exemption (AUD-02, R1).
            $threshold = $rule->param('employee_exempt_daily_average_wage');
            $divisor = (float) $rule->param('daily_wage_divisor', 26);
            $exempt = is_numeric($threshold) && $divisor > 0 && round($esiWagesFullMonth / $divisor, 2) <= (float) $threshold;
            $esi = ['wages' => $esiWagesFullMonth, 'wage_ceiling' => (float) $rule->param('wage_ceiling'), 'employee_rate' => (float) $rule->param('employee_rate'),
                'covered' => $covered, 'employee' => $covered && ! $exempt ? $this->round($esiWagesFullMonth * $rule->param('employee_rate'), $rule) : 0.0];
        }

        return ['pf' => $pf, 'esi' => $esi];
    }

    /** @deprecated Phase 5: use context(); kept for callers of the Phase 4 API. */
    public function profile(PayrollComputation $c): CompanyStatutoryProfile
    {
        return CompanyStatutoryProfile::query()->where('company_id', $c->period->company_id)->first()
            ?? new CompanyStatutoryProfile(CompanyStatutoryProfile::defaults() + ['company_id' => $c->period->company_id]);
    }

    /** Months of income each PT schedule basis is stated on. */
    public const PT_BASIS_MONTHS = ['monthly' => 1, 'half_yearly' => 6, 'annual' => 12];

    /**
     * Professional tax for a month from a state's rule parameters (owner, 2026-11-28: PT state-wise, as each state's Act
     * says). The slabs are stated on the basis the law uses — a month's salary (most states), a half-year's (Kerala,
     * Tamil Nadu, Puducherry) or a year's (Bihar, Jharkhand, Manipur, Madhya Pradesh as amounts) — and the month's PT
     * wages are scaled to it. With `deduction_months` the period's tax is deducted only in those months (Bihar's whole
     * year from the September salary; Tamil Nadu's half-years from the August and January pay bills); without, a
     * half-yearly or annual tax is spread evenly over its months. `month_slabs` replaces the slabs in one month (Madhya
     * Pradesh's 12th-month amounts per band); `february_amount` / `march_amount` replace the top band's amount only
     * (Maharashtra's ₹175 band stays ₹175 in February); `female_exempt_upto` exempts women up to a monthly salary
     * (Maharashtra); `min_annual_salary` (by tax regime, or one figure) charges only above a year's salary (Punjab's State
     * Development Tax, payable only where income is above the income-tax exemption limit).
     *
     * @param  array<string, mixed>  $p  the rule version's parameters
     * @return array{amount: float, due: bool, basis: array<string, mixed>}
     */
    public static function professionalTax(array $p, float $monthlyWages, int $month, ?string $gender = null, ?string $regime = null, ?CarbonInterface $born = null, ?CarbonInterface $on = null): array
    {
        $basisName = array_key_exists((string) ($p['basis'] ?? 'monthly'), self::PT_BASIS_MONTHS) ? (string) ($p['basis'] ?? 'monthly') : 'monthly';
        $factor = self::PT_BASIS_MONTHS[$basisName];
        $months = isset($p['deduction_months']) && is_array($p['deduction_months']) ? array_map('intval', $p['deduction_months']) : null;
        $income = round($monthlyWages * $factor, 2);
        $basis = ['pt_basis' => $basisName, 'pt_income' => $income] + ($months !== null ? ['deduction_months' => $months] : []);

        if ($months !== null && ! in_array($month, $months, true)) {
            return ['amount' => 0.0, 'due' => false, 'basis' => $basis];
        }
        if (isset($p['min_annual_salary'])) {
            $limit = is_array($p['min_annual_salary']) ? ($p['min_annual_salary'][$regime ?: 'new'] ?? $p['min_annual_salary']['new'] ?? null) : $p['min_annual_salary'];
            if ($limit !== null && $monthlyWages * 12 <= (float) $limit) {
                return ['amount' => 0.0, 'due' => true, 'basis' => $basis + ['below_min_annual_salary' => (float) $limit]];
            }
        }
        // Statutory closure 2026-12-16: an exemption by age (Assam FTX.76/2006/2: "any person above the age of 60 years …
        // subject to the condition that his gross income does not exceed Rs.5.00 lakhs in a financial year"). Payroll knows
        // salary only, so the income limit is read on a year's salary at this month's rate, as min_annual_salary is.
        if (isset($p['exempt_above_age']) && $born !== null && $on !== null && $born->copy()->addYears((int) $p['exempt_above_age'])->lt($on->copy()->startOfDay())
            && (! isset($p['exempt_max_annual_income']) || $monthlyWages * 12 <= (float) $p['exempt_max_annual_income'])) {
            return ['amount' => 0.0, 'due' => true, 'basis' => $basis + ['age_exempt_above' => (int) $p['exempt_above_age']]];
        }
        if (isset($p['female_exempt_upto']) && $gender === 'female' && $monthlyWages <= (float) $p['female_exempt_upto']) {
            return ['amount' => 0.0, 'due' => true, 'basis' => $basis + ['female_exempt' => true]];
        }

        $slabs = (array) (($p['month_slabs'][$month] ?? $p['month_slabs'][(string) $month] ?? null) ?? ($p['slabs'] ?? []));
        $amount = self::slab($slabs, $income);
        if ($factor === 1) {
            // A special-month amount replaces the top band's amount only.
            $topBand = $amount > 0 && self::inTopSlab($slabs, $income);
            if ($month === 2 && isset($p['february_amount']) && $topBand) {
                $amount = (float) $p['february_amount'];
            }
            if ($month === 3 && isset($p['march_amount']) && $topBand) {
                $amount = (float) $p['march_amount'];
            }
        } elseif ($months === null) {
            $amount = round($amount / $factor, 2); // a half-yearly or annual tax spread evenly over its months
        }

        return ['amount' => round($amount, 2), 'due' => true, 'basis' => $basis];
    }

    /**
     * Labour welfare fund for a month from a state's rule parameters, or null when nothing is due this month (not a
     * contribution month, no wages, or wages outside the state's limits). Flat amounts (`employee_amount` /
     * `employer_amount`), amounts by wage band (`slabs` = [upper monthly wages or null, employee, employer]), or a rate of
     * wages up to a cap with the employer paying a multiple (Haryana: 0.2% up to ₹35, employer twice). `wage_ceiling`
     * leaves out employees paid above it; `wage_floor` those paid below it.
     *
     * @param  array<string, mixed>  $p
     * @return array{employee: float, employer: float, basis: array<string, mixed>}|null
     */
    public static function labourWelfareFund(array $p, float $wages, int $month): ?array
    {
        if (! in_array($month, array_map('intval', (array) ($p['months'] ?? [])), true) || $wages <= 0) {
            return null;
        }
        if (($p['wage_ceiling'] ?? null) !== null && $wages > (float) $p['wage_ceiling']) {
            return null;
        }
        if (($p['wage_floor'] ?? null) !== null && $wages < (float) $p['wage_floor']) {
            return null;
        }
        $basis = ['gross' => round($wages, 2)];
        if (isset($p['slabs']) && is_array($p['slabs']) && $p['slabs'] !== []) {
            foreach ($p['slabs'] as $band) {
                [$upper, $employee, $employer] = array_pad(array_values((array) $band), 3, 0);
                if ($upper === null || $wages <= (float) $upper) {
                    return ['employee' => (float) $employee, 'employer' => (float) $employer, 'basis' => $basis + ['band_upto' => $upper]];
                }
            }

            return null;
        }
        if (($p['employee_rate'] ?? null) !== null) {
            $employee = min(round($wages * (float) $p['employee_rate'], 2), (float) ($p['employee_cap'] ?? PHP_FLOAT_MAX));

            return ['employee' => $employee, 'employer' => round($employee * (float) ($p['employer_multiplier'] ?? 1), 2), 'basis' => $basis + ['rate' => $p['employee_rate'], 'cap' => $p['employee_cap'] ?? null]];
        }

        return ['employee' => (float) ($p['employee_amount'] ?? 0), 'employer' => (float) ($p['employer_amount'] ?? 0), 'basis' => $basis];
    }

    /** @param  array<int, array{0: float|null, 1: float}>  $slabs */
    /** Whether the value falls in the open-ended top slab ([null, amount]). */
    public static function inTopSlab(array $slabs, float $value): bool
    {
        foreach ($slabs as [$upper]) {
            if ($upper === null || $value <= $upper) {
                return $upper === null;
            }
        }

        return false;
    }

    public static function slab(array $slabs, float $value): float
    {
        foreach ($slabs as [$upper, $amount]) {
            if ($upper === null || $value <= $upper) {
                return (float) $amount;
            }
        }

        return 0.0;
    }

    private function round(float $amount, ComplianceRule $rule): float
    {
        return match ($rule->param('round', 'nearest')) {
            'ceil' => ceil($amount),
            'floor' => floor($amount),
            'none' => round($amount, 2),
            default => round($amount),
        };
    }

    /** Year-to-date taxable earnings and TDS from finalized entries in the same financial year, before the given period. */
    public static function yearToDate(int $employeeId, string $fyStart, string $paidBefore, ?int $exceptPeriodId = null): array
    {
        // Phase 7: payments made in the tax year before this payment (payment date, else period end).
        $entries = PayrollEntry::query()->with('lines')
            ->where('employee_id', $employeeId)
            ->whereHas('run', fn ($q) => $q->whereIn('status', ['finalized', 'paid']))
            ->whereHas('run.period', fn ($q) => $q->whereRaw('coalesce(payment_date, end_date) >= ?', [$fyStart])->whereRaw('coalesce(payment_date, end_date) < ?', [$paidBefore])
                ->when($exceptPeriodId, fn ($q, $id) => $q->whereKeyNot($id)))
            ->get();

        return [
            'taxable' => round($entries->sum(fn ($e) => (float) $e->taxable_earnings), 2),
            'tds' => round($entries->sum(fn ($e) => $e->amount('TDS')), 2),
            'pf_employee' => round($entries->sum(fn ($e) => $e->amount('PF_EE')), 2),
            'pt' => round($entries->sum(fn ($e) => $e->amount('PT')), 2),
            // HROne parity HP-3: voluntary PF and NPS count towards the employee's deductions.
            'vpf' => round($entries->sum(fn ($e) => $e->amount('VPF')), 2),
            'nps_employee' => round($entries->sum(fn ($e) => $e->lines->where('classification', 'nps_employee')->sum('amount')), 2),
            'nps_employer' => round($entries->sum(fn ($e) => $e->lines->where('classification', 'nps_employer')->sum('amount')), 2),
            'hra' => round($entries->sum(fn ($e) => $e->lines->where('classification', 'hra')->sum('amount')), 2),
            'basic' => round($entries->sum(fn ($e) => $e->lines->whereIn('classification', ['basic', 'da'])->sum('amount')), 2),
            'months' => $entries->count(),
        ];
    }

    public static function declarationFor(int $employeeId, string $financialYear): ?EmployeeTaxDeclaration
    {
        return EmployeeTaxDeclaration::query()->where('employee_id', $employeeId)->where('financial_year', $financialYear)->first();
    }

    /** Identifies the exact statutory rule version behind a line (Phase 4 §28, §59). @return array<string, mixed> */
    public function ruleRef(ComplianceRule $rule): array
    {
        return [
            'rule' => $rule->label(), 'rule_id' => $rule->id, 'rule_code' => $rule->code, 'rule_version' => $rule->version,
            'jurisdiction' => $rule->jurisdiction, 'state' => $rule->state, 'effective_from' => $rule->effective_from?->toDateString(),
            'verification_status' => $rule->verification_status ?? ComplianceRule::DRAFT, 'source' => $rule->source,
            'rule_checksum' => $rule->checksum, 'source_url' => $rule->source_url,
            // Phase 7 §12: enough to reproduce and explain the calculation.
            'effective_to' => $rule->effective_to?->toDateString(),
            'evidence_reference' => $rule->source_url ?? $rule->source,
        ];
    }

    /**
     * Phase 5 Part F: resolve a rule for an applicable statute. A missing rule is never skipped
     * silently, and an unverified one is flagged; both block finalization when enforcement is on.
     */
    private function rule(PayrollComputation $c, string $code, CarbonInterface $on, ?string $state = null, string $jurisdiction = 'IN'): ?ComplianceRule
    {
        $rule = $this->rules->resolve($code, $on, $state, $jurisdiction);
        $where = $jurisdiction.($state ? "/{$state}" : '');

        if ($rule === null) {
            $c->exception('statutory_rule_missing', "{$code} applies but no rule version for {$where} is effective on {$on->toDateString()}; nothing was deducted.", ComplianceRules::enforced());

            return null;
        }

        return $this->consult($c, $rule, $on);
    }

    /**
     * 2026-11-29 statutory audit (AUD-01, owner-approved R2): a rule the month depends on without producing a line of its
     * own — the Labour Code wage definition (CODE_WAGES), the gratuity rate inside CTC — goes through the same gate as
     * the rules above: recorded on the entry, and an unverified or notice-affected version raises the same exception
     * (blocking under enforcement). Nothing happens when no version is in force (before the Codes, before the packs).
     */
    public function consultIfAny(PayrollComputation $c, string $code, CarbonInterface $on, ?string $state = null, string $jurisdiction = 'IN'): ?ComplianceRule
    {
        $rule = $this->rules->resolve($code, $on, $state, $jurisdiction);

        return $rule === null ? null : $this->consult($c, $rule, $on);
    }

    /** Record a rule on the entry and raise the verification and notice exceptions, once per rule and month. */
    private function consult(PayrollComputation $c, ComplianceRule $rule, CarbonInterface $on): ComplianceRule
    {
        if (isset($c->inputs['rules_consulted'][$rule->id])) {
            return $rule;
        }
        $where = $rule->jurisdiction.($rule->state ? "/{$rule->state}" : '');

        // Every rule consulted is recorded, even when it produces no line (e.g. an ESI ceiling test).
        $c->inputs['rules_consulted'][$rule->id] = $this->ruleRef($rule);

        if ($notice = $this->rules->pendingNotice($rule, $on)) {
            $c->exception('statutory_change_pending', "{$rule->label()} ({$where}) is affected by a regulatory change from {$notice->effective_date->toDateString()}: {$notice->title}.", ComplianceRules::enforced());
        }

        if (! $rule->isVerified()) {
            $c->exception('unverified_statutory_rule', "{$rule->label()} ({$where}) is {$rule->verification_status}, not verified against an official source.", ComplianceRules::enforced());
        }

        return $rule;
    }
}
