<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Compensation\Support\CompensationComponentLine;
use App\Domain\Compensation\Support\CompensationSegment;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\PfOptions;
use App\Domain\Compliance\Services\StatutoryContexts;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Compliance\Services\VerifiedThresholds;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\Compliance\Support\StatutoryContext;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Enterprise\Services\CountryPacks;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Services\EstablishmentAssignments;
use App\Domain\Payroll\Models\EmployeePaymentMode;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Payroll\Support\FormulaVariables;
use App\Domain\Payroll\Support\RegularTakeHome;
use App\Filament\Support\Compensation\SalaryFormat;
use App\Support\Money\IndianNumber;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * HROne parity PO-2 (matrix 25 §25.2.2 #12, #22, #23): what a salary proposal gives the employee, before anyone approves
 * it — read-only, nothing stored, no payroll run touched.
 *
 * - Breakup: StructureFormulas::preview over the proposal's structure version with the employee's CTC, fixed amounts and
 *   inputs, attributes and PF options (wage basis), for a full month of the effective date — the structure preview, for
 *   this employee.
 * - Statutory deductions estimate ((D) contributions, (E) recurring deductions, net take home excluding TDS): the
 *   statutory engine on an in-memory computation of that month (StatutoryEngine::apply; never saved), from the rule
 *   version in force — owner, 2026-11-28: a version still waiting for verification is estimated and marked as a draft
 *   (before, only VERIFIED versions were, so employer PF showed and employee PF did not). PT and LWF follow the
 *   employee's state (StateLevies: a state without the levy is "not applicable"). The gratuity provision and whether it
 *   is inside CTC come with it. TDS is not estimated (HROne's take home excludes it too).
 * - Salary insights: the structure preview's advisory wage-share guardrail, and the Code on Wages share and minimum wage
 *   only from verified WAGES / MIN_WAGE rule versions (else "No verified rule", as the salary letter checks say).
 * - Payment mode: how the employee is paid on the effective date (read-only; changed on Payroll → Payment modes).
 */
final class SalaryProposalPreview
{
    /** Statute => [label, rule code, the parameter VerifiedThresholds tests (null = the rule version itself)]. */
    public const SCHEMES = [
        'EPF' => ['Provident fund', 'EPF', 'employee_rate'],
        'ESI' => ['Employees\' state insurance', 'ESI', 'employee_rate'],
        'PT' => ['Professional tax', 'PT', null],
        'LWF' => ['Labour welfare fund', 'LWF', null],
    ];

    /** The engine's line codes, by the scheme they come from. */
    private const LINES = ['PF_EE' => 'EPF', 'PF_ER' => 'EPF', 'PF_ADMIN' => 'EPF', 'VPF' => 'EPF', 'ESI_EE' => 'ESI', 'ESI_ER' => 'ESI', 'PT' => 'PT', 'LWF_EE' => 'LWF', 'LWF_ER' => 'LWF'];

    public function __construct(
        private readonly StructureFormulas $formulas,
        private readonly StatutoryEngine $statutory,
        private readonly StatutoryContexts $contexts,
        private readonly VerifiedThresholds $thresholds,
        private readonly PayCycle $cycle,
        private readonly PaymentModes $modes,
        private readonly PfOptions $pfOptions,
        private readonly EstablishmentAssignments $establishments,
        private readonly ComplianceRules $rules,
        private readonly StateLevies $levies,
    ) {}

    /**
     * @return array{on: Carbon, inputs: array<string, mixed>, lines: list<array<string, mixed>>, preview: array<string, mixed>, estimate: array<string, mixed>, checks: list<array{check: string, state: string, text: string}>, pay_mode: array{label: string, set: bool}}
     */
    public function for(Employee $employee, CompensationSegment $segment): array
    {
        $on = $segment->from->copy()->startOfDay();
        $figures = $this->figures($employee, $segment);

        return [
            'on' => $on,
            'inputs' => $figures['inputs'],
            'lines' => $figures['lines'],
            'preview' => $figures['preview'],
            'estimate' => $figures['estimate'],
            'checks' => $this->checks($employee, $segment, $figures['preview'], $on),
            'pay_mode' => $this->payMode($employee, $on),
        ];
    }

    /**
     * The money of one compensation segment, without the checks and the payment mode: the breakup (StructureFormulas::preview)
     * and the statutory estimate of its month — what the current salary view, the before / after comparison and the
     * gross / net revision solver (SalaryRevisions) read. The payroll month, the statutory context and the employee's
     * formula values are worked out once per employee and date on this instance, so a solver trying several amounts
     * reads them once.
     *
     * @param  bool  $someMonths  also work out what is deducted only in some months (a solver trying amounts needs no such list)
     * @return array{inputs: array<string, mixed>, lines: list<array<string, mixed>>, preview: array<string, mixed>, estimate: array<string, mixed>}
     */
    public function figures(Employee $employee, CompensationSegment $segment, bool $someMonths = true): array
    {
        $employee->loadMissing(['statutoryDetail', 'person']);
        $on = $segment->from->copy()->startOfDay();
        [$period, $context] = $this->monthOf($employee, $on);
        $lines = self::lines($segment);
        $inputs = $this->inputs($employee, $segment, $context);
        $preview = $this->formulas->preview($lines, $segment->parameters, $inputs);

        return ['inputs' => $inputs, 'lines' => $lines, 'preview' => $preview, 'estimate' => $this->estimate($employee, $segment, $period, $context, $preview, $someMonths)];
    }

    /**
     * Run a callback that previews many breakups of the same employee (a solver): the component catalogue is read once.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function remembering(callable $callback): mixed
    {
        $this->formulas->rememberCatalogue();
        try {
            return $callback();
        } finally {
            $this->formulas->rememberCatalogue(false);
        }
    }

    /** @var array<string, array{0: PayrollPeriod, 1: StatutoryContext}> employee id|date => the month and its statutory context */
    private array $months = [];

    /** @var array<string, array{attributes: array<string, mixed>, pf_restrict_to_ceiling: bool}> employee id|date => formula values */
    private array $employeeInputs = [];

    /**
     * Where the employee's statutory obligations sit on a date, as payroll would resolve them for that month: the
     * establishment, the state for PT and LWF and where it comes from, and the company's settings.
     */
    public function contextOn(Employee $employee, CarbonInterface $on): StatutoryContext
    {
        $employee->loadMissing('statutoryDetail');

        return $this->monthOf($employee, $on->copy()->startOfDay())[1];
    }

    /**
     * Owner, 2026-11-28: "if ESI does not meet the norms, it cannot be switched on". The employee's wages for the ESI
     * ceiling on a salary — under the Labour Codes from 21 Nov 2025 (CodeWages: basic, DA and retaining allowance in full,
     * the rest of the ESI-counted earnings above half of them added back), before then the ESI-counted earnings — against
     * the ceiling of the ESI rule in force (₹21,000 a month). Eligible when the wages are within the ceiling.
     *
     * @param  array<string, mixed>|null  $figures  figures() of the segment, when already worked out
     * @return array{wages: float, ceiling: ?float, eligible: bool, code: bool, rule: ?string}
     */
    public function esiEligibility(Employee $employee, CompensationSegment $segment, ?array $figures = null): array
    {
        $figures ??= $this->figures($employee, $segment);
        $on = $segment->from->copy()->startOfDay();
        $byCode = $segment->components->mapWithKeys(fn (CompensationComponentLine $line) => [$line->component->code => $line->component]);
        $core = 0.0;
        $total = 0.0;
        foreach ($figures['preview']['rows'] ?? [] as $row) {
            $component = $byCode[$row['code']] ?? null;
            if ($component === null || $row['monthly'] === null || ! $component->isEarning() || ! StructureFormulas::calculated($component)) {
                continue;
            }
            if (! (bool) ($component->esi_eligibility_wages ?? $component->esi_applicable)) {
                continue;
            }
            $total += (float) $row['monthly'];
            $core += CodeWages::isCore($component->classification, $on) ? (float) $row['monthly'] : 0.0;
        }
        $code = CodeWages::inForce($on);
        $wages = $code ? CodeWages::of(round($core, 2), round($total, 2), $on) : round($total, 2);
        $rule = $this->rules->resolve('ESI', $on);
        $ceiling = is_numeric($rule?->param('wage_ceiling')) ? (float) $rule->param('wage_ceiling') : null;

        return ['wages' => $wages, 'ceiling' => $ceiling, 'eligible' => $ceiling === null || ($wages > 0 && $wages <= $ceiling), 'code' => $code, 'rule' => $rule?->label()];
    }

    /** @return array{0: PayrollPeriod, 1: StatutoryContext} */
    private function monthOf(Employee $employee, CarbonInterface $on): array
    {
        $key = $employee->id.'|'.$on->toDateString();
        if (! isset($this->months[$key])) {
            $period = $this->period($employee, $on);
            $this->months[$key] = [$period, $this->contexts->for($employee, $period)];
        }

        return $this->months[$key];
    }

    /**
     * The preview's inputs, as the salary annexure and the readiness panel pass them, with the employee's PF wage basis.
     *
     * @return array<string, mixed>
     */
    public function inputs(Employee $employee, CompensationSegment $segment, ?StatutoryContext $context = null): array
    {
        $on = $segment->from->copy()->startOfDay();
        $context ??= $this->monthOf($employee, $on)[1];
        $key = $employee->id.'|'.$on->toDateString();
        $this->employeeInputs[$key] ??= [
            'attributes' => FormulaVariables::employeeAttributes($employee, $on),
            // HROne parity PY-15: the employee's own PF wage basis, else the establishment's (as payroll decides it).
            'pf_restrict_to_ceiling' => match ($this->pfOptions->for((int) $employee->id, $on)?->wage_basis) {
                'ceiling' => true, 'actual' => false, default => $context->restrictPfToCeiling(),
            },
        ];

        return [
            'ctc_annual' => $segment->compensation->ctcAnnual, 'variable_target_annual' => $segment->compensation->variableTargetAnnual,
            'values' => $segment->compensation->componentValues, 'ctc_mode' => $segment->ctcMode,
            'attributes' => $this->employeeInputs[$key]['attributes'], 'days' => 30,
            'pf_restrict_to_ceiling' => $this->employeeInputs[$key]['pf_restrict_to_ceiling'],
            // Owner, 2026-12-20: all the company pays by law is part of the CTC: the schemes payroll applies to the employee.
            ...StructureFormulas::statutoryInputs($employee, $on, $context),
            // Owner, 2026-12-21: the structure decides whether the company's PF and the statutory bonus are part of the CTC.
            ...$segment->ctcChoices(),
            // Owner, 2026-11-28: the company decides whether gratuity is part of CTC or over and above it.
            'gratuity_in_ctc' => (bool) ($context->legacy->getAttributes()['gratuity_in_ctc'] ?? false),
            'gratuity_applies' => EmployeeStatutoryDetail::gratuityAppliesTo($employee),
            'on' => $on,
        ];
    }

    /** @return list<array{component: SalaryComponent, formula_override: ?string, sort_order: int}> */
    public static function lines(CompensationSegment $segment): array
    {
        return $segment->components->map(fn (CompensationComponentLine $line) => ['component' => $line->component, 'formula_override' => $line->formulaOverride, 'sort_order' => $line->sortOrder])->values()->all();
    }

    /**
     * The statutory deductions and contributions of the month: the statutory engine on an in-memory computation of the
     * breakup (nothing is saved), from the rule version in force on the month's last day. Owner, 2026-11-28 ("employee PF
     * is not showing though PF is on"): a rule version still waiting for verification is estimated too, marked as a draft
     * — the employer's PF the structure balances against already came from it, so both sides now show. Professional tax
     * and LWF follow the employee's state: a state without the levy says so (not applicable); no state, no estimate. ESI
     * says when the employee's wages under the Code are above the ceiling.
     *
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function estimate(Employee $employee, CompensationSegment $segment, PayrollPeriod $period, StatutoryContext $context, array $preview, bool $someMonths = true): array
    {
        $on = $period->end_date->copy()->startOfDay();
        $gross = (float) ($preview['totals']['gross'] ?? 0);
        $otherDeductions = (float) ($preview['totals']['deductions'] ?? 0);
        $out = ['month' => Carbon::create((int) $period->year, (int) $period->month, 1)->format('M Y'), 'schemes' => [], 'employee' => [], 'employer' => [],
            'employee_total' => 0.0, 'employer_total' => 0.0, 'gross' => $gross, 'other_deductions' => $otherDeductions, 'take_home' => null, 'complete' => false,
            'provisional' => false, 'note' => null, 'gratuity' => $this->gratuity($preview, $on), 'some_months' => []];

        if (($preview['errors'] ?? []) !== []) {
            $out['note'] = 'The breakup has errors, so no deductions are estimated.';

            return $out;
        }
        if (app(CountryPacks::class)->statutoryEngine($context->jurisdiction()) !== 'india') {
            $out['note'] = 'The estimate covers India\'s PF, ESI, professional tax and labour welfare fund; this employee is paid under '.$context->jurisdiction().' rules.';

            return $out;
        }

        $detail = $employee->statutoryDetail;
        $applies = [
            'EPF' => $context->applies('EPF') && ($detail?->pf_applicable ?? true),
            'ESI' => $context->applies('ESI') && ($detail?->esic_applicable ?? true),
            'PT' => $context->applies('PT') && ($detail?->pt_applicable ?? true),
            'LWF' => $context->applies('LWF') && ($detail?->lwf_applicable ?? true),
        ];
        $states = ['PT' => $context->ptState, 'LWF' => $context->lwfState];
        $levy = ['PT' => 'professional tax', 'LWF' => 'labour welfare fund'];
        $used = [];
        // 2026-12-02 (owner): the take-home is the regular one (RegularTakeHome), the same whichever month it is worked out
        // for. A deduction made only in some months (LWF; professional tax where a state collects it half-yearly) stays out
        // of it and is listed with its months and amount; one made every month with another amount in one of them
        // (professional tax in February) counts at its ordinary amount. Payroll deducts each in its own month.
        $periodic = [];
        $special = [];
        foreach (self::SCHEMES as $scheme => [$label, $code, $parameter]) {
            $state = $states[$scheme] ?? null;
            $where = $state !== null ? ($this->levies->name($state) ?? $state) : null;
            if (! $applies[$scheme]) {
                $out['schemes'][$scheme] = ['label' => $label, 'state' => 'not_applicable', 'rule' => null, 'verified' => null, 'text' => 'Does not apply to this employee.'];

                continue;
            }
            if (array_key_exists($scheme, $states) && $state === null) {
                $out['schemes'][$scheme] = ['label' => $label, 'state' => 'no_state', 'rule' => null, 'verified' => null, 'text' => 'Choose the employee\'s state to estimate this.'];

                continue;
            }
            if (array_key_exists($scheme, $states)) {
                $levied = $scheme === 'PT' ? $this->levies->pt($state, $on) : $this->levies->lwf($state, $on);
                if ($levied === false) {
                    $out['schemes'][$scheme] = ['label' => $label, 'state' => 'not_levied', 'rule' => null, 'verified' => null, 'text' => "{$where} has no {$levy[$scheme]}: not applicable."];

                    continue;
                }
            }
            $rule = $this->rules->resolve($code, $on, $state);
            if ($rule === null) {
                $out['schemes'][$scheme] = ['label' => $label, 'state' => 'no_rule', 'rule' => null, 'verified' => null,
                    'text' => 'No '.mb_strtolower($label).' rule version'.($where ? ' for '.$where : '').' is in force yet: not estimated.'];

                continue;
            }
            $verified = $this->thresholds->rule($code, $parameter, $on, $state) !== null;
            $used[$scheme] = (int) $rule->id;
            $out['schemes'][$scheme] = ['label' => $label, 'state' => 'estimated', 'rule' => $rule->label(), 'verified' => $verified,
                'text' => 'Estimated from '.$rule->label().($verified ? ' (verified).' : ', a draft not yet verified.')];
            $out['provisional'] = $out['provisional'] || ! $verified;
            $months = match ($scheme) {
                'LWF' => array_map('intval', (array) $rule->param('months', [])),
                'PT' => $rule->param('deduction_months') !== null ? array_map('intval', (array) $rule->param('deduction_months')) : null,
                default => null,
            };
            if ($months !== null && count(array_unique($months)) < 12) {
                sort($months);
                $periodic[$scheme] = ['label' => $label, 'months' => array_values(array_unique($months)), 'rule' => $rule->label(), 'verified' => $verified, 'employee' => 0.0, 'employer' => 0.0];
            } elseif ($scheme === 'PT') {
                $special = array_values(array_unique(array_map('intval', [...array_keys((array) $rule->param('month_slabs', [])),
                    ...($rule->param('february_amount') !== null ? [2] : []), ...($rule->param('march_amount') !== null ? [3] : [])])));
            }
        }

        if ($used !== []) {
            $month = (int) $period->month;
            $ordinary = collect([$month, 4, 5, 6, 7, 8, 9, 10, 11, 12, 1, 2, 3])->first(fn (int $m) => ! in_array($m, $special, true)) ?? $month;
            try {
                $computation = $this->statutoryMonth($employee, $segment, $period, $preview, $month);
                $ptLines = $ordinary === $month ? $computation->lines : $this->statutoryMonth($employee, $segment, $period, $preview, $ordinary)->lines;
            } catch (Throwable $e) {
                report($e);
                $out['note'] = 'The statutory estimate could not be worked out for this breakup.';

                return $out;
            }
            $lines = [...array_filter($computation->lines, fn (array $l) => $l['code'] !== 'PT'), ...array_filter($ptLines, fn (array $l) => $l['code'] === 'PT')];
            foreach ($lines as $line) {
                $scheme = self::LINES[$line['code']] ?? null;
                if ($scheme === null || ! isset($used[$scheme]) || (float) $line['amount'] <= 0) {
                    continue;
                }
                // Only lines worked out from the rule version named above (VPF is the employee's own choice under it).
                $ruleId = $line['basis']['rule_id'] ?? null;
                if ($line['code'] !== 'VPF' && (int) $ruleId !== $used[$scheme]) {
                    continue;
                }
                $entry = ['code' => $line['code'], 'name' => $line['name'], 'scheme' => $scheme, 'amount' => round((float) $line['amount'], 2)];
                if (isset($periodic[$scheme])) {
                    continue;
                }
                if ($line['type'] === 'deduction') {
                    $out['employee'][] = $entry;
                } elseif ($line['type'] === 'employer_contribution') {
                    $out['employer'][] = $entry;
                }
            }
            // ESI: covered or not by the employee's wages under the Code against the ceiling.
            if (($out['schemes']['ESI']['state'] ?? null) === 'estimated' && ($missed = $computation->inputs['esi_not_covered'] ?? null) !== null) {
                $out['schemes']['ESI']['state'] = 'not_covered';
                $out['schemes']['ESI']['text'] = 'Not covered: '.($missed['wage_definition'] === 'code_wages' ? 'wages under the Labour Codes' : 'ESI wages').' of '
                    .IndianNumber::format((float) $missed['eligibility_wages'], 0).' a month are above the '.IndianNumber::format((float) $missed['wage_ceiling'], 0).' ESI ceiling.';
            }
            $out['esi_wages'] = isset($computation->inputs['esi_not_covered']) ? (float) $computation->inputs['esi_not_covered']['eligibility_wages']
                : collect($computation->lines)->firstWhere('code', 'ESI_EE')['basis']['eligibility_wages'] ?? null;
        }

        foreach ($periodic as $scheme => $p) {
            // Worked out by the same engine as payroll, in the first month it is deducted.
            $due = $someMonths ? $this->dueIn($employee, $segment, $period, $preview, $scheme, $p['months'][0], $used[$scheme]) : [];
            foreach ($due as $line) {
                $mine = $line['type'] === 'deduction';
                $p[$mine ? 'employee' : 'employer'] += $line['amount'];
                $out['some_months'][] = ['scheme' => $scheme, 'code' => $line['code'], 'employer' => ! $mine, 'label' => $p['label'].($mine ? '' : ' (paid by the employer)'),
                    'months' => $p['months'], 'amount' => $line['amount'], 'instead_of' => null];
            }
            $amounts = collect(['from the employee' => $p['employee'], 'by the employer' => $p['employer']])->filter(fn ($a) => $a > 0)
                ->map(fn ($a, $who) => IndianNumber::format($a, 0).' '.$who)->implode(' and ');
            $out['schemes'][$scheme]['state'] = 'periodic';
            $out['schemes'][$scheme]['text'] = 'Deducted only in '.RegularTakeHome::months($p['months']).($amounts !== '' ? ": {$amounts}" : '')
                .' ('.$p['rule'].($p['verified'] ? '' : ', a draft').'), so it is not in the monthly figures.'
                .($scheme === 'LWF' && ($setAside = (float) ($preview['totals']['lwf_employer'] ?? 0)) > 0 ? ' The company\'s share is part of the CTC: '.IndianNumber::format($setAside, 0).' is set aside a month.' : '');
        }
        if ($someMonths && $special !== [] && isset($used['PT'])) {
            $usual = (float) (collect($out['employee'])->firstWhere('code', 'PT')['amount'] ?? 0.0);
            foreach ($special as $m) {
                $amount = (float) (collect($this->dueIn($employee, $segment, $period, $preview, 'PT', $m, $used['PT']))->firstWhere('code', 'PT')['amount'] ?? 0.0);
                if (abs($amount - $usual) >= 0.005) {
                    $row = ['scheme' => 'PT', 'code' => 'PT', 'employer' => false, 'label' => $out['schemes']['PT']['label'], 'months' => [$m], 'amount' => $amount, 'instead_of' => $usual];
                    $out['some_months'][] = $row;
                    $out['schemes']['PT']['text'] .= ' '.RegularTakeHome::sentence($row).'; the monthly figures use the ordinary amount.';
                }
            }
        }
        $out['employee_total'] = round(array_sum(array_column($out['employee'], 'amount')), 2);
        $out['employer_total'] = round(array_sum(array_column($out['employer'], 'amount')), 2);
        $out['complete'] = collect($out['schemes'])->every(fn (array $s) => in_array($s['state'], self::SETTLED, true));
        $out['take_home'] = round($gross - $otherDeductions - $out['employee_total'], 2);

        return $out;
    }

    /**
     * The statutory engine on an in-memory month: the breakup's lines, then the statutory blocks as of the estimate's own
     * date (the same rule versions), for the calendar month given. Nothing is saved.
     *
     * @param  array<string, mixed>  $preview
     */
    private function statutoryMonth(Employee $employee, CompensationSegment $segment, PayrollPeriod $period, array $preview, int $month): PayrollComputation
    {
        if ($month !== (int) $period->month) {
            $period = $period->replicate();
            $period->month = $month;
        }
        $computation = new PayrollComputation($employee, $period, $segment);
        $byCode = $segment->components->mapWithKeys(fn (CompensationComponentLine $line) => [$line->component->code => $line->component]);
        foreach ($preview['rows'] as $row) {
            $component = $byCode[$row['code']] ?? null;
            if ($component !== null && $row['monthly'] !== null && (float) $row['monthly'] > 0 && StructureFormulas::calculated($component)) {
                $computation->fromComponent($component, (float) $row['monthly']);
            }
        }
        $this->statutory->apply($computation);

        return $computation;
    }

    /**
     * What one scheme comes to in a month: its lines from the rule version in force.
     *
     * @param  array<string, mixed>  $preview
     * @return list<array{code: string, type: string, amount: float}>
     */
    private function dueIn(Employee $employee, CompensationSegment $segment, PayrollPeriod $period, array $preview, string $scheme, int $month, int $ruleId): array
    {
        try {
            $lines = $this->statutoryMonth($employee, $segment, $period, $preview, $month)->lines;
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return collect($lines)->filter(fn (array $l) => (self::LINES[$l['code']] ?? null) === $scheme && (int) ($l['basis']['rule_id'] ?? 0) === $ruleId && (float) $l['amount'] > 0)
            ->map(fn (array $l) => ['code' => (string) $l['code'], 'type' => (string) $l['type'], 'amount' => round((float) $l['amount'], 2)])->values()->all();
    }

    /** Scheme states that leave nothing unknown about the month's deductions. */
    public const SETTLED = ['estimated', 'not_applicable', 'periodic', 'not_levied', 'not_covered'];

    /**
     * The gratuity provision of the breakup (StructureFormulas: 15/26 of a month's wages under the Code, a twelfth of it
     * a month) and whether the company keeps it inside CTC or over and above it.
     *
     * @param  array<string, mixed>  $preview
     * @return array{amount: float, in_ctc: bool, wages: ?float, rule: ?string}|null
     */
    private function gratuity(array $preview, CarbonInterface $on): ?array
    {
        $amount = (float) ($preview['totals']['gratuity'] ?? 0);
        if ($amount <= 0) {
            return null;
        }

        return ['amount' => round($amount, 2), 'in_ctc' => (bool) ($preview['totals']['gratuity_in_ctc'] ?? false), 'wages' => $preview['totals']['gratuity_wages'] ?? null,
            'rule' => $this->rules->resolve('GRATUITY', $on)?->label()];
    }

    /**
     * HROne's salary insights for the proposal: the advisory guardrail of the structure preview, then the statutory checks
     * that need verified rule data.
     *
     * @param  array<string, mixed>  $preview
     * @return list<array{check: string, state: string, text: string}>
     */
    private function checks(Employee $employee, CompensationSegment $segment, array $preview, CarbonInterface $on): array
    {
        if (($preview['errors'] ?? []) !== []) {
            return [['check' => 'salary', 'state' => 'not_run', 'text' => 'The breakup has errors: the salary checks did not run.']];
        }
        $gross = (float) ($preview['totals']['gross'] ?? 0);
        $share = $preview['totals']['wage_share'] ?? null;
        $guardrail = config('humiq.payroll.guardrails.wage_share');
        $out = [];
        // 2026-12-10: gross pay plus what the employer pays inside the CTC must come to the CTC; over it, the structure's
        // formulas pay more than was agreed (StructureFormulas::preview names the formula).
        $ctcMonthly = (float) ($preview['totals']['ctc_monthly'] ?? 0);
        $difference = (float) ($preview['totals']['difference'] ?? 0);
        if ($segment->ctcMode !== 'components' && $ctcMonthly > 0) {
            $money = fn (float $amount): string => SalaryFormat::money($amount, $segment->compensation->currency);
            $out[] = abs($difference) >= 1
                ? ['check' => 'ctc', 'state' => 'attention', 'text' => 'The breakup is '.$money(abs($difference)).' a month '.($difference < 0 ? 'more' : 'less').' than the CTC of '.$money($ctcMonthly).'.']
                : ['check' => 'ctc', 'state' => 'ok', 'text' => 'The breakup adds up to the CTC.'];
        }
        if ($share !== null && is_array($guardrail)) {
            $out[] = (float) $share < (float) $guardrail['min_percent']
                ? ['check' => 'guardrail', 'state' => 'attention', 'text' => "Exclusions are greater than wages: basic and DA are {$share}% of gross pay, below the advisory {$guardrail['min_percent']}%."]
                : ['check' => 'guardrail', 'state' => 'ok', 'text' => "Wages are greater than exclusions: basic and DA are {$share}% of gross pay (advisory {$guardrail['min_percent']}%)."];
        }

        $byCode = $segment->components->mapWithKeys(fn (CompensationComponentLine $line) => [$line->component->code => $line->component]);
        $classes = (array) config('humiq.payroll.guardrails.wage_share.classifications', ['basic', 'da']);
        $wages = 0.0;
        foreach ($preview['rows'] as $row) {
            $component = $byCode[$row['code']] ?? null;
            if ($component !== null && $row['monthly'] !== null && $component->isEarning() && in_array($component->classification, $classes, true)) {
                $wages += (float) $row['monthly'];
            }
        }
        $wages = round($wages, 2);

        $verifiedShare = $this->thresholds->value('WAGES', 'min_wage_share', $on);
        if ($verifiedShare === null) {
            $out[] = ['check' => 'wage_share', 'state' => 'no_rule', 'text' => 'No verified wage rule, so the Code on Wages is not checked.'];
        } elseif ($gross > 0) {
            $percent = round($wages / $gross * 100, 1);
            $out[] = $percent < $verifiedShare['value']
                ? ['check' => 'wage_share', 'state' => 'attention', 'text' => "Not compliant with the Code on Wages: basic and DA are {$percent}% of gross pay, below {$verifiedShare['value']}% ({$verifiedShare['rule']})."]
                : ['check' => 'wage_share', 'state' => 'ok', 'text' => "Compliant with the Code on Wages: basic and DA are {$percent}% of gross pay ({$verifiedShare['rule']})."];
        }

        $state = $this->establishments->resolve($employee, $on)['establishment']?->state;
        $state = filled($state) ? strtoupper((string) $state) : null;
        $minimum = $state !== null ? $this->thresholds->value('MIN_WAGE', 'monthly_minimum', $on, $state) : null;
        if ($minimum === null) {
            $out[] = ['check' => 'minimum_wage', 'state' => 'no_rule', 'text' => 'No verified minimum wage rule'.($state ? ' for '.$state : ' as the establishment has no state').', so not checked.'];
        } else {
            $out[] = $wages < $minimum['value']
                ? ['check' => 'minimum_wage', 'state' => 'attention', 'text' => "Wages are less than the defined minimum wage of {$state} ({$minimum['rule']})."]
                : ['check' => 'minimum_wage', 'state' => 'ok', 'text' => "Wages are at or above the minimum wage of {$state} ({$minimum['rule']})."];
        }

        return $out;
    }

    /** @return array{label: string, set: bool} */
    private function payMode(Employee $employee, CarbonInterface $on): array
    {
        $mode = $this->modes->for((int) $employee->id, $on);
        if ($mode === null) {
            return ['label' => EmployeePaymentMode::MODES['online_transfer'].' (the default)', 'set' => false];
        }
        $account = $mode->salaryAccount?->label();

        return ['label' => $mode->summary().($account ? ' · from '.$account : '').' (from '.$mode->effective_from->format('j M Y').')', 'set' => true];
    }

    /** The employee's payroll month holding the date: its period when one exists, else an unsaved stand-in (never created here). */
    private function period(Employee $employee, CarbonInterface $on): PayrollPeriod
    {
        $companyId = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->effectiveOn($on)
            ->orderByDesc('effective_from')->value('company_id')
            ?? EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->orderByDesc('effective_from')->value('company_id')
            ?? Company::query()->orderBy('id')->value('id');
        [$year, $month] = $this->cycle->monthContaining((int) $companyId, Carbon::parse($on));
        $existing = PayrollPeriod::query()->where('company_id', $companyId)->where('year', $year)->where('month', $month)->first();
        if ($existing !== null) {
            return $existing;
        }
        try {
            [$start, $end] = $this->cycle->bounds((int) $companyId, $year, $month);
        } catch (Throwable) {
            [$start, $end] = [Carbon::create($year, $month, 1), Carbon::create($year, $month, 1)->endOfMonth()];
        }

        return new PayrollPeriod(['company_id' => $companyId, 'year' => $year, 'month' => $month, 'start_date' => Carbon::parse($start)->toDateString(), 'end_date' => Carbon::parse($end)->toDateString(), 'status' => 'open']);
    }
}
