<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Compensation\Services\CompensationDefaults;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Compliance\Support\StatutoryContext;
use App\Domain\Employment\Models\Employee;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Support\BonusBasis;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Payroll\Support\FormulaVariables;
use App\Domain\Payroll\Support\WholeRupees;
use App\Support\Money\IndianNumber;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Design-time help for salary structures (§30): the check that catches formula mistakes when a draft
 * is saved or submitted (instead of at the payroll run), and the breakup preview for a sample CTC.
 *
 * Both follow PayrollCalculator's rules: lines run in sort order (ties in the order given), a line's
 * formula is SalaryComponent::formulaFor(override), a fixed line takes the amount on the employee's
 * compensation, results are rounded and never negative, and statutory and one-off lines are not
 * calculated here. Statutory deductions stay with the compliance engine; the employer-PF and employer-ESI estimates
 * used for balancing to CTC (pf_employer, esi_employer) and a full month's employee PF and ESI are shown. All the company
 * pays by law is part of the CTC (owner, 2026-12-20): employer PF, the PF administration and EDLI charges, employer ESI and
 * a twelfth of the year's labour welfare fund come off the balance, whether its formula names them or not. A structure can
 * have two of them the other way (owner, 2026-12-21): employer PF with its charges over the CTC (`pf_in_ctc` false), then
 * nothing comes off for it and formulas read it as 0; and the statutory bonus in the CTC (`bonus_in_ctc` true), then a
 * twelfth of the year's bonus comes off like the charges and is paid once a year by a bonus run (BonusRuns). Owner,
 * 2026-12-22: from April 2026 (StatutoryEngine::EMPLOYER_IN_CTC_FROM), and the structure can have the PF charges alone over
 * the CTC (`pf_charges_in_ctc` false).
 *
 * A line is ['component' => SalaryComponent, 'formula_override' => ?string, 'sort_order' => int].
 */
final class StructureFormulas
{
    /** The salary component codes, while a read-only caller asked to keep them (rememberCatalogue). */
    private ?array $catalogue = null;

    private bool $remember = false;

    public function __construct(private readonly FormulaEngine $formulas, private readonly StatutoryEngine $statutory) {}

    /**
     * Remediation I.8: a read-only caller that checks many breakups (payroll readiness) reads the component catalogue
     * once instead of once per breakup. Off again, it reads it each time (components may be added meanwhile).
     */
    public function rememberCatalogue(bool $remember = true): void
    {
        $this->remember = $remember;
        $this->catalogue = null;
    }

    /**
     * HROne setup parity BP-2: `$options` carries the version's `ctc_mode` (ctc, the default, or components) and
     * `balancing_component_id` (null = none). Input components are read anywhere in the structure and never calculated;
     * a balancing component must be the last CTC line and balance to ctc_monthly; a structure built from components may
     * not use CTC in its formulas. Without inputs or options the check is as before.
     *
     * @param  list<array{component: SalaryComponent, formula_override?: ?string, sort_order?: int}>  $lines
     * @param  array<string, float|int|string>  $parameters
     * @param  array{ctc_mode?: ?string, balancing_component_id?: int|string|null}  $options
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public function check(array $lines, array $parameters = [], array $options = []): array
    {
        $errors = [];
        $warnings = [];
        $ordered = self::ordered($lines);
        $position = [];
        $inputs = [];
        foreach ($ordered as $i => $line) {
            $position[$line['component']->variableName()] = $i;
            if ($line['component']->isInput()) {
                $inputs[$line['component']->variableName()] = true;
                if (filled($line['formula_override'] ?? null)) {
                    $errors[] = "{$line['component']->code} is an input taken from each employee's compensation; remove its formula override.";
                }
            }
        }
        $componentsMode = ($options['ctc_mode'] ?? 'ctc') === 'components';

        foreach ($parameters as $name => $value) {
            $name = (string) $name;
            if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name)) {
                $errors[] = "Parameter “{$name}”: use lowercase letters, digits and _, starting with a letter.";
            } elseif (in_array($name, FormulaVariables::reserved(), true) || in_array($name, FormulaVariables::statutory(), true)) {
                $errors[] = "Parameter “{$name}” is a reserved name; choose another.";
            } elseif (isset($position[$name])) {
                $errors[] = "Parameter “{$name}” has the same name as the component ".strtoupper($name).'; choose another.';
            }
            if (! is_numeric($value)) {
                $errors[] = "Parameter “{$name}” must be a number.";
            }
        }

        $catalogue = $this->remember && $this->catalogue !== null ? $this->catalogue
            : SalaryComponent::query()->pluck('code')->map(fn ($code) => strtolower((string) $code))->all();
        if ($this->remember) {
            $this->catalogue = $catalogue;
        }
        $known = [...array_keys(FormulaVariables::PAY), ...array_keys(FormulaVariables::EMPLOYEE), ...array_map('strval', array_keys($parameters)), ...array_keys($position)];

        foreach ($ordered as $i => $line) {
            $component = $line['component'];
            $code = $component->code;
            $formula = self::calculated($component) ? $component->formulaFor($line['formula_override'] ?? null) : null;
            if ($formula === null) {
                continue;
            }
            try {
                $this->formulas->validate($formula);
            } catch (RuntimeException $e) {
                $errors[] = "{$code}: {$e->getMessage()}";

                continue;
            }

            $names = $this->formulas->variablesIn($formula);
            foreach ($names as $name) {
                if ($componentsMode && in_array($name, ['ctc_annual', 'ctc_monthly', 'gross_monthly', 'pf_employer', 'esi_employer', 'gratuity_ctc'], true)) {
                    $errors[] = "{$code} uses {$name}: this structure is built from component amounts, and its CTC is worked out from them. Use amounts, inputs or parameters instead.";

                    continue;
                }
                if (isset(FormulaVariables::PAY[$name]) || isset(FormulaVariables::EMPLOYEE[$name]) || array_key_exists($name, $parameters) || isset($inputs[$name])) {
                    continue;
                }
                if ($name === $component->variableName()) {
                    $errors[] = "{$code} uses itself.";
                } elseif (isset($position[$name])) {
                    $other = $ordered[$position[$name]]['component'];
                    if (! self::calculated($other)) {
                        $errors[] = "{$code} uses {$other->code}, which ".($other->is_statutory ? 'is statutory' : 'is paid through adjustments').' and is not calculated by formulas.';
                    } elseif ($position[$name] > $i) {
                        $errors[] = "{$code} uses {$other->code}, which is calculated after it. Give {$other->code} a lower sort order than {$code}.";
                    }
                } elseif (in_array($name, FormulaVariables::statutory(), true)) {
                    $errors[] = "{$code} uses ".strtoupper($name).': statutory amounts are worked out after earnings by the compliance engine and cannot be used in formulas (pf_employer and esi_employer are available for balancing to CTC).';
                } elseif (in_array($name, $catalogue, true)) {
                    $errors[] = "{$code} uses ".strtoupper($name).", which is not in this structure. Add it above {$code}.";
                } else {
                    $hint = self::closest($name, $known);
                    $errors[] = "{$code} uses an unknown name “{$name}”".($hint ? "; did you mean “{$hint}”?" : '.').' A formula can use the variables in the formula guide, the structure parameters and the components above it.';
                }
            }

            // 2026-12-10: gross_monthly already leaves out all the employer pays inside the CTC.
            if (in_array('gross_monthly', $names, true) && ($twice = array_values(array_intersect(['pf_employer', 'esi_employer', 'gratuity_ctc'], $names))) !== []) {
                $warnings[] = "{$code} takes ".implode(', ', $twice).' off gross_monthly, which already leaves '.(count($twice) === 1 ? 'it' : 'them').' out: it counts twice.';
            }
            if (in_array('pf_employer', $names, true)) {
                $later = collect($ordered)->slice($i + 1)
                    ->filter(fn ($l) => self::calculated($l['component']) && $l['component']->pf_applicable && $l['component']->type === 'earning')
                    ->map(fn ($l) => $l['component']->code)->values();
                if ($later->isNotEmpty()) {
                    $warnings[] = "{$code} uses pf_employer, which counts only the PF wages above it; {$later->implode(', ')} ".($later->count() === 1 ? 'is' : 'are').' PF wages and come'.($later->count() === 1 ? 's' : '').' later.';
                }
            }
        }

        if (filled($options['balancing_component_id'] ?? null)) {
            $errors = [...$errors, ...$this->balancingErrors($ordered, (int) $options['balancing_component_id'], $componentsMode)];
        }

        return ['errors' => array_values(array_unique($errors)), 'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * HROne setup parity BP-2 (CTC balancing component): the remainder formula for a balancing component — CTC less every
     * other line of the structure that is part of CTC, and less the employer PF estimate when the structure has PF wages and
     * the employer ESI estimate when it has ESI wages. The PF charges and the welfare fund need no name of their own: the
     * breakup takes them off the same component.
     *
     * @param  list<array{component: SalaryComponent, formula_override?: ?string, sort_order?: int}>  $lines
     */
    public function balancingFormula(array $lines, SalaryComponent $balancing): string
    {
        $ordered = self::ordered($lines);
        $others = collect($ordered)->filter(fn ($l) => self::calculated($l['component']) && $l['component']->include_in_ctc && $l['component']->code !== $balancing->code)
            ->map(fn ($l) => $l['component']->variableName())->values()->all();
        $pf = collect($ordered)->contains(fn ($l) => self::calculated($l['component']) && $l['component']->pf_applicable && $l['component']->type === 'earning');
        $esi = collect($ordered)->contains(fn ($l) => self::calculated($l['component']) && $l['component']->type === 'earning'
            && ($l['component']->esi_applicable || $l['component']->esi_eligibility_wages));

        return 'max(0, '.implode(' - ', ['ctc_monthly', ...$others, ...($pf ? ['pf_employer'] : []), ...($esi ? ['esi_employer'] : [])]).')';
    }

    /**
     * HROne setup parity BP-2 ("disable CTC"): the annual CTC a structure built from component amounts gives an employee:
     * twelve times the monthly lines that are part of CTC plus the employer PF estimate on their PF wages (when PF
     * applies), under the statutory rules in force on the date. Owner, 2026-12-20: and all else the company pays by law (the
     * PF charges, employer ESI and the labour welfare fund). Owner, 2026-12-21: without PF where the structure has it over the
     * CTC, and with the statutory bonus where it has it inside.
     *
     * @param  list<array{component: SalaryComponent, formula_override?: ?string, sort_order?: int}>  $lines
     * @param  array<string, float|int|string>  $parameters
     * @param  array<string, mixed>  $values  monthly amounts and inputs by component code
     * @param  array<string, mixed>  $attributes  the employee's formula values (FormulaVariables::EMPLOYEE)
     * @param  array<string, mixed>  $statutory  which schemes apply to the employee (statutoryInputs), and the structure's choices
     */
    public function componentsCtc(array $lines, array $parameters, array $values, array $attributes, CarbonInterface $on, array $statutory): float
    {
        $preview = $this->preview($lines, $parameters, ['ctc_mode' => 'components', 'values' => $values, 'attributes' => $attributes, 'on' => $on, 'pf_restrict_to_ceiling' => true] + $statutory);
        if ($preview['errors'] !== []) {
            throw new RuntimeException(implode(' ', $preview['errors']));
        }

        return round($preview['totals']['ctc_monthly'] * 12, 2);
    }

    /** @return list<string> */
    private function balancingErrors(array $ordered, int $componentId, bool $componentsMode): array
    {
        if ($componentsMode) {
            return ['A structure built from component amounts has no CTC to balance; leave the balancing component empty.'];
        }
        $index = collect($ordered)->search(fn ($l) => (int) $l['component']->id === $componentId);
        if ($index === false) {
            return ['The balancing component must be one of the structure\'s components.'];
        }
        $component = $ordered[$index]['component'];
        if (! self::calculated($component) || ! $component->include_in_ctc || ! $component->isEarning()) {
            return ["{$component->code} cannot balance to CTC: choose an earning that is part of CTC and calculated every month."];
        }
        $errors = [];
        $formula = $component->formulaFor($ordered[$index]['formula_override'] ?? null);
        if ($formula === null || array_intersect($this->safeVariables($formula), ['ctc_monthly', 'ctc_annual', 'gross_monthly']) === []) {
            $errors[] = "{$component->code} balances to CTC, so its formula must work from ctc_monthly, e.g. ".$this->balancingFormula($ordered, $component).'.';
        }
        $after = collect($ordered)->slice($index + 1)->filter(fn ($l) => self::calculated($l['component']) && $l['component']->include_in_ctc)->map(fn ($l) => $l['component']->code)->values();
        if ($after->isNotEmpty()) {
            $errors[] = "{$after->implode(', ')} ".($after->count() === 1 ? 'is' : 'are')." part of CTC but calculated after the balancing component {$component->code}; give {$component->code} the highest sort order.";
        }

        return $errors;
    }

    /** @return list<string> */
    private function safeVariables(string $formula): array
    {
        try {
            return $this->formulas->variablesIn($formula);
        } catch (RuntimeException) {
            return [];
        }
    }

    /**
     * The monthly breakup a structure gives for a sample CTC.
     *
     * @param  list<array{component: SalaryComponent, formula_override?: ?string, sort_order?: int}>  $lines
     * @param  array<string, float|int|string>  $parameters
     * @param  array{ctc_annual?: float|int|string|null, variable_target_annual?: float|int|string|null, values?: array<string, mixed>, attributes?: array<string, mixed>, days?: int|string|null, pf_applies?: bool, pf_restrict_to_ceiling?: bool, esi_applies?: bool, esi_disability?: bool, esi_relief_from?: mixed, gratuity_in_ctc?: bool, gratuity_applies?: bool, lwf_state?: ?string, pf_in_ctc?: bool, bonus_in_ctc?: bool, pf_charges_in_ctc?: bool, on?: mixed}  $inputs
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, errors: list<string>, warnings: list<string>}
     */
    public function preview(array $lines, array $parameters, array $inputs): array
    {
        $componentsMode = ($inputs['ctc_mode'] ?? 'ctc') === 'components';
        ['errors' => $errors, 'warnings' => $warnings] = $this->check($lines, $parameters, ['ctc_mode' => $inputs['ctc_mode'] ?? null, 'balancing_component_id' => $inputs['balancing_component_id'] ?? null]);
        $ctcAnnual = max(0.0, (float) ($inputs['ctc_annual'] ?? 0));
        $ctcMonthly = round($ctcAnnual / 12, 2);
        $days = max(1, (int) ($inputs['days'] ?? 30));
        $on = Carbon::parse($inputs['on'] ?? now())->startOfDay();
        $pfApplies = (bool) ($inputs['pf_applies'] ?? true);
        $restrict = (bool) ($inputs['pf_restrict_to_ceiling'] ?? true);
        // 2026-12-07: ESI as payroll applies it — the employee's switch, the disability ceiling and the employer's relief.
        $esiApplies = (bool) ($inputs['esi_applies'] ?? true);
        $esiDisability = (bool) ($inputs['esi_disability'] ?? false);
        $esiReliefFrom = $inputs['esi_relief_from'] ?? null;
        $values = [];
        foreach ((array) ($inputs['values'] ?? []) as $code => $amount) {
            if (filled($code) && is_numeric($amount)) {
                $values[strtoupper(trim((string) $code))] = (float) $amount;
            }
        }
        $attributes = [];
        foreach ((array) ($inputs['attributes'] ?? []) as $name => $value) {
            $name = strtolower(trim((string) $name));
            if (isset(FormulaVariables::EMPLOYEE[$name])) {
                $attributes[$name] = FormulaVariables::EMPLOYEE[$name][0] === 'number' ? (float) $value : trim((string) $value);
            }
        }

        $ordered = self::ordered($lines);
        $inputNames = collect($ordered)->filter(fn ($l) => $l['component']->isInput())->mapWithKeys(fn ($l) => [$l['component']->variableName() => true])->all();
        $pfWages = array_values(collect($ordered)->filter(fn ($l) => self::calculated($l['component']) && $l['component']->pf_applicable && $l['component']->type === 'earning')->map(fn ($l) => $l['component']->variableName())->all());
        // Owner, 2026-11-28: the company keeps the gratuity provision inside CTC or over and above it. Inside, it comes out
        // of the balancing component (the structure's last CTC earning worked out from CTC) — through gratuity_ctc in its
        // formula, or taken off it here when the formula does not say so (structures made before the choice existed).
        // Owner, 2026-12-19: someone outside gratuity (a consultant) has no provision, so the CTC gives nothing up for it.
        $gratuityApplies = (bool) ($inputs['gratuity_applies'] ?? true);
        $gratuityInCtc = $gratuityApplies && (bool) ($inputs['gratuity_in_ctc'] ?? false) && ! $componentsMode;
        // Owner, 2026-12-20 ("everything would be part of ctc"): all the company pays by law is part of the CTC, never over it —
        // employer PF, the PF administration and EDLI charges, employer ESI and, a twelfth of the year's share a month, the
        // labour welfare fund of the employee's state (`lwf_state`; null = no fund; it is paid in its own months). What the
        // balancing component's formula does not take out itself comes off it here; a structure built from component amounts
        // adds it to its CTC instead.
        $allInCtc = StatutoryEngine::employerInCtc($on);
        $comesOff = $allInCtc && ! $componentsMode;
        $lwfState = filled($inputs['lwf_state'] ?? null) ? (string) $inputs['lwf_state'] : null;
        // Owner, 2026-12-21: the structure's own choices, whichever month it is — employer PF with its charges over the CTC, and
        // the statutory bonus in it.
        $pfInCtc = (bool) ($inputs['pf_in_ctc'] ?? true);
        $bonusInCtc = (bool) ($inputs['bonus_in_ctc'] ?? false);
        // Owner, 2026-12-22: and the PF administration and EDLI charges over the CTC while the company's PF is in it.
        $chargesTaken = $pfInCtc && (bool) ($inputs['pf_charges_in_ctc'] ?? true);
        $balancing = $gratuityInCtc ? $this->balancingCode($ordered) : null;
        $gives = $comesOff || ($bonusInCtc && ! $componentsMode) ? $this->employerCostCode($ordered) : null;
        $gratuityRate = $this->statutory->gratuityRateOn($on);
        // Owner, 2026-12-10: gross_monthly is the CTC less what the employer pays inside it — all it pays by law (before
        // April 2026 employer PF, and employer ESI when a formula takes esi_employer out) and the gratuity provision when
        // the company keeps it inside CTC — settled over the passes below with them. Payroll reads the settled figure.
        $esiInCtc = $comesOff || collect($ordered)->contains(fn ($l) => self::calculated($l['component']) && ($f = $l['component']->formulaFor($l['formula_override'] ?? null)) !== null
            && in_array('esi_employer', $this->safeVariables($f), true));
        // Owner, 2026-11-28: from 21 Nov 2025 PF wages are wages under the Labour Codes — the core (basic, DA, retaining
        // allowance and the earnings marked PF applicable) in full, the rest of gross pay above half of it (CodeWages), as
        // PayrollComputation::pfWages. They depend on the balancing component that employer PF is taken from, so a few
        // passes settle employer PF (and the gratuity provision inside CTC) on the whole breakup.
        $codeOn = CodeWages::inForce($on);
        $earningNames = fn (callable $where) => array_values(collect($ordered)->filter(fn ($l) => self::calculated($l['component']) && $l['component']->type === 'earning' && $where($l['component']))
            ->map(fn ($l) => $l['component']->variableName())->all());
        $pfCounted = $earningNames(fn (SalaryComponent $c) => $c->include_in_gross || $c->pf_applicable);
        $pfCoreNames = $earningNames(fn (SalaryComponent $c) => $c->pf_applicable || CodeWages::isCore($c->classification, $on));
        $pfWagesOf = function (array $full) use ($codeOn, $pfWages, $pfCounted, $pfCoreNames, $on): float {
            if (! $codeOn) {
                return round(array_sum(array_intersect_key($full, array_flip($pfWages))), 2);
            }

            return CodeWages::of(round(array_sum(array_intersect_key($full, array_flip($pfCoreNames))), 2), round(array_sum(array_intersect_key($full, array_flip($pfCounted))), 2), $on);
        };
        // ESI as StatutoryEngine::apply() reads it: the eligibility test over the earnings counted for the ceiling, contributions
        // over the ESI-applicable ones — under the Labour Codes the core in full and the rest above half of the total.
        $esiCeilingNames = $earningNames(fn (SalaryComponent $c) => (bool) ($c->esi_eligibility_wages ?? $c->esi_applicable));
        $esiWageNames = $earningNames(fn (SalaryComponent $c) => (bool) $c->esi_applicable);
        $coreNames = $earningNames(fn (SalaryComponent $c) => CodeWages::isCore($c->classification, $on));
        $esiWagesOf = function (array $full, array $names) use ($codeOn, $coreNames, $on): float {
            $total = round(array_sum(array_intersect_key($full, array_flip($names))), 2);

            return $codeOn ? CodeWages::of(round(array_sum(array_intersect_key($full, array_flip(array_intersect($names, $coreNames)))), 2), $total, $on) : $total;
        };
        $esiOf = fn (array $full, bool $assumeCovered = false): ?array => $esiApplies
            ? $this->statutory->esiOn($esiWagesOf($full, $esiCeilingNames), $esiWagesOf($full, $esiWageNames), $on, $esiDisability, $esiReliefFrom, $assumeCovered)
            : null;
        $lwfNames = $earningNames(fn (SalaryComponent $c) => (bool) ($c->lwf_wages ?? $c->include_in_gross));
        $lwfYear = fn (array $full): float => $lwfState === null ? 0.0 : $this->statutory->employerLwfForYear($lwfState, round(array_sum(array_intersect_key($full, array_flip($lwfNames))), 2), $on);

        // The month's share of the statutory bonus, as a bonus run will pay it: on basic + DA up to the calculation ceiling at the
        // employer's percentage, less the bonus the structure already pays every month (a run counts that as paid). Nothing is due
        // above the eligibility ceiling: like ESI it is worked out as if due, then tested on the pay it leaves.
        $bonusRule = $bonusInCtc ? $this->statutory->bonusRuleOn($on) : null;
        $bonusRate = $bonusRule !== null ? app(BonusRuns::class)->rateUnder($bonusRule) : 0.0;
        $bonusNames = $earningNames(fn (SalaryComponent $c) => in_array($c->classification, BonusBasis::WAGE_CLASSES, true));
        $bonusPaidNames = $earningNames(fn (SalaryComponent $c) => in_array($c->classification, BonusBasis::PAID_CLASSES, true));
        $bonusWagesOf = fn (array $full): float => round(array_sum(array_intersect_key($full, array_flip($bonusNames))), 2);
        $bonusOf = fn (array $full): float => $bonusRule === null || ($wages = $bonusWagesOf($full)) <= 0 ? 0.0
            : WholeRupees::component(BonusBasis::ofYear($wages, $bonusRule, $bonusRate) / 12 - array_sum(array_intersect_key($full, array_flip($bonusPaidNames))));
        $bonusDue = fn (array $full): bool => $bonusRule !== null && $bonusWagesOf($full) <= (float) $bonusRule->param('eligibility_ceiling');

        // One pass over the lines. $taken: what comes out of the CTC, from the pass before (null: worked out on the lines above).
        // $assume: what has a wage limit (ESI, the bonus) and is still worked out as if the pay were within it.
        $evaluate = function (array $taken, array $assume) use ($ordered, $lwfYear, $pfInCtc, $chargesTaken, $comesOff, $bonusInCtc, $bonusOf, $bonusDue, $bonusWagesOf, $inputNames, $pfWagesOf, $pfApplies, $esiOf, $on, $restrict, $ctcAnnual, $ctcMonthly, $inputs, $days, $attributes, $parameters, $values, $balancing, $gives, $allInCtc, $gratuityInCtc, $esiInCtc): array {
            $full = [];
            $errors = [];
            $warnings = [];
            $used = ['pf' => null, 'charges' => null, 'esi' => null, 'bonus' => null];
            $grossUsed = null;
            $gratuity = $taken['gratuity'];
            $pfEmployer = function () use (&$full, &$used, $taken, $pfWagesOf, $pfApplies, $pfInCtc, $on, $restrict): float {
                return $pfInCtc ? $used['pf'] = $taken['pf'] ?? ($pfApplies ? $this->statutory->employerPfOn($pfWagesOf($full), $on, $restrict) : 0.0) : 0.0;
            };
            $pfCharges = function () use (&$full, &$used, $taken, $pfWagesOf, $pfApplies, $chargesTaken, $on, $restrict): float {
                return $chargesTaken ? $used['charges'] = $taken['charges'] ?? ($pfApplies ? $this->statutory->pfChargesOn($pfWagesOf($full), $on, $restrict) : 0.0) : 0.0;
            };
            // First pass: on the lines above, as if covered; later passes on the whole breakup (settled below).
            $esiEmployer = function () use (&$full, &$used, $taken, $esiOf): float {
                return $used['esi'] = $taken['esi'] ?? (float) ($esiOf($full, true)['employer'] ?? 0.0);
            };
            $bonus = function () use (&$full, &$used, $taken, $bonusInCtc, $bonusOf): float {
                return $bonusInCtc ? $used['bonus'] = $taken['bonus'] ?? $bonusOf($full) : 0.0;
            };
            $resolve = function (string $name) use (&$full, &$grossUsed, $taken, $pfEmployer, $pfCharges, $esiEmployer, $bonus, $ctcAnnual, $ctcMonthly, $inputs, $days, $attributes, $parameters, $values, $inputNames, $gratuity, $allInCtc, $gratuityInCtc, $esiInCtc) {
                return match (true) {
                    array_key_exists($name, $full) => $full[$name],
                    isset($inputNames[$name]) => $values[strtoupper($name)] ?? 0.0,
                    $name === 'ctc_annual' => $ctcAnnual,
                    $name === 'ctc_monthly' => $ctcMonthly,
                    $name === 'gross_monthly' => $grossUsed = round($ctcMonthly - $pfEmployer() - ($allInCtc ? $pfCharges() : 0.0) - ($esiInCtc ? $esiEmployer() : 0.0) - ($gratuityInCtc ? $gratuity : 0.0) - $bonus() - $taken['lwf'], 2),
                    $name === 'variable_target_annual' => (float) ($inputs['variable_target_annual'] ?? 0),
                    in_array($name, ['days_in_period', 'paid_days'], true) => (float) $days,
                    in_array($name, ['lop_days', 'overtime_minutes', 'overtime_hours'], true) => 0.0,
                    $name === 'pf_employer' => $pfEmployer(),
                    $name === 'esi_employer' => $esiEmployer(),
                    $name === 'gratuity_ctc' => $gratuityInCtc ? $gratuity : 0.0,
                    isset(FormulaVariables::EMPLOYEE[$name]) => $attributes[$name] ?? (FormulaVariables::EMPLOYEE[$name][0] === 'number' ? 0.0 : ''),
                    array_key_exists($name, $parameters) => (float) $parameters[$name],
                    array_key_exists(strtoupper($name), $values) => $values[strtoupper($name)],
                    default => null,
                };
            };

            $rows = [];
            $usesPf = false;
            $usesEsi = false;
            foreach ($ordered as $line) {
                $component = $line['component'];
                $row = ['code' => $component->code, 'name' => $component->name, 'type' => $component->type, 'sort_order' => (int) ($line['sort_order'] ?? 0),
                    'source' => null, 'formula' => null, 'monthly' => null, 'annual' => null, 'error' => null, 'note' => null];
                if ($component->isInput() && ! $component->is_statutory) {
                    $rows[] = ['source' => 'input', 'note' => 'Each employee’s own '.$component->variableName().', never paid'
                        .(array_key_exists($component->code, $values) ? ' (sample '.IndianNumber::format($values[$component->code], 2).')' : '')] + $row;

                    continue;
                }
                if (! self::calculated($component)) {
                    $rows[] = ['source' => $component->is_statutory ? 'statutory' : 'one_off', 'note' => $component->is_statutory ? 'Worked out by the compliance engine in payroll' : 'Paid through adjustments, not every month'] + $row;

                    continue;
                }

                $formula = $component->formulaFor($line['formula_override'] ?? null);
                $row['formula'] = $formula;
                $row['source'] = $formula === null ? 'fixed' : (filled($line['formula_override'] ?? null) ? 'override' : 'formula');
                try {
                    $amount = $formula !== null ? $this->formulas->evaluate($formula, $resolve) : ($values[$component->code] ?? 0.0);
                    $usesPf = $usesPf || ($formula !== null && array_intersect(['pf_employer', 'gross_monthly'], $this->formulas->variablesIn($formula)) !== []);
                    $usesEsi = $usesEsi || ($formula !== null && in_array('esi_employer', $this->formulas->variablesIn($formula), true));
                } catch (RuntimeException $e) {
                    $row['error'] = $e->getMessage();
                    $errors[] = "{$component->code}: {$e->getMessage()}";
                    $amount = 0.0;
                }
                if ($amount < 0) {
                    $warnings[] = "{$component->code} works out to ".IndianNumber::format($amount, 2).' and is paid as 0: payroll never pays a negative component. Wrap the formula in max(0, …) if that is intended.';
                }
                // Owner, 2026-12-11: a whole rupee, never negative (WholeRupees), before later formulas read it.
                $amount = WholeRupees::component($amount);
                if ($component->code === $balancing && $gratuity > 0 && $formula !== null && array_intersect(['gratuity_ctc', 'gross_monthly'], $this->safeVariables($formula)) === []) {
                    $amount = WholeRupees::component($amount - $gratuity);
                    $row['note'] = 'Less the gratuity provision of '.IndianNumber::format($gratuity, 2).' a month: gratuity is part of CTC for this company.';
                }
                if ($component->code === $gives && $formula !== null) {
                    $off = $this->employerCostsOff($formula, ['employer_in_ctc' => $comesOff, 'pf_employer' => $pfEmployer, 'pf_charges' => $pfCharges, 'esi_employer' => $esiEmployer, 'lwf_employer' => $taken['lwf'], 'bonus_set_aside' => $bonus]);
                    if ($off !== []) {
                        $amount = WholeRupees::component($amount - array_sum($off));
                        $row['note'] = trim($row['note'].' Less what the company pays by law, part of CTC: '
                            .collect($off)->map(fn (float $cost, string $name) => self::EMPLOYER_COSTS[$name].' '.IndianNumber::format($cost, 2))->implode(', ').' a month.');
                    }
                }
                $full[$component->variableName()] = $amount;
                if ($formula === null && ! array_key_exists($component->code, $values)) {
                    $row['note'] = 'Fixed amount set on each employee’s compensation; enter a sample value to include it';
                }
                $rows[] = ['monthly' => $amount, 'annual' => round($amount * 12, 2)] + $row;
            }

            // Employer PF on the whole breakup's PF wages (what formulas used may be from an earlier pass or the lines above).
            $pfWages = $pfWagesOf($full);
            $esi = $esiOf($full);

            return ['rows' => $rows, 'usesPf' => $usesPf, 'used' => $used, 'pf_wages' => $pfWages, 'gross_used' => $grossUsed,
                'pf' => $pfApplies ? $this->statutory->employerPfOn($pfWages, $on, $restrict) : 0.0,
                'charges' => $pfApplies ? $this->statutory->pfChargesOn($pfWages, $on, $restrict) : 0.0, 'errors' => $errors, 'warnings' => $warnings,
                'usesEsi' => $usesEsi, 'esi' => $esi, 'bonus_wages' => $bonusWagesOf($full), 'covered' => ['esi' => (bool) ($esi['covered'] ?? false), 'bonus' => $bonusInCtc && $bonusDue($full)],
                'esi_target' => $assume['esi'] ? (float) ($esiOf($full, true)['employer'] ?? 0.0) : 0.0, 'bonus_target' => $assume['bonus'] ? $bonusOf($full) : 0.0, 'lwf_year' => $lwfYear($full)];
        };

        // The gratuity provision: 15/26 of a month's wages under the Code (CodeWages) for each year, set aside a twelfth a
        // month — on the earnings, which (inside CTC) depend on it; a few passes settle it.
        $provision = function (array $rows) use ($ordered, $gratuityRate, $gratuityApplies, $on): array {
            $byCode = collect($ordered)->mapWithKeys(fn ($l) => [$l['component']->code => $l['component']]);
            $core = 0.0;
            $total = 0.0;
            foreach ($rows as $row) {
                $component = $byCode[$row['code']] ?? null;
                if ($component === null || $row['monthly'] === null || ! $component->isEarning() || ! $component->include_in_gross) {
                    continue;
                }
                $total += (float) $row['monthly'];
                $core += CodeWages::isCore($component->classification, $on) ? (float) $row['monthly'] : 0.0;
            }
            $wages = CodeWages::of(round($core, 2), round($total, 2), $on);

            return ['wages' => $wages, 'amount' => $gratuityApplies && $gratuityRate !== null ? WholeRupees::component($wages * $gratuityRate) : 0.0];
        };
        // Each amount taken out of the CTC follows the pay it leaves, so it is worked out again on the breakup it gives until
        // none changes. A rupee's rounding can flip an amount between two figures (a rupee more pay, a rupee more PF): it keeps
        // the higher one, so the CTC is never exceeded, and payroll takes off the same. One kept on the way, while the others
        // still moved, goes back to what is due when the month holds with it. The welfare fund set aside starts at nothing, and the month is settled again while the pay it leaves asks for more. Months before April 2026 settle as
        // they did when they were paid: employer PF is not kept, and what has settled is not followed further — unless the structure
        // has the statutory bonus in the CTC, which none of them had.
        $follows = $allInCtc || $bonusInCtc;
        $settle = function (array $taken, array $assume) use ($evaluate, $provision, $allInCtc, $codeOn, $gratuityInCtc): array {
            $run = $evaluate($taken, $assume);
            $settled = $provision($run['rows']);
            $used = $run['used'] + ['gratuity' => $taken['gratuity']];
            // gross_monthly takes employer PF on the whole breakup, under the Labour Codes or not.
            $due = ['pf' => $allInCtc || $codeOn || $run['gross_used'] !== null ? $run['pf'] : null, 'charges' => $allInCtc ? $run['charges'] : null,
                'esi' => round($run['esi_target'], 2), 'bonus' => round($run['bonus_target'], 2), 'gratuity' => $gratuityInCtc ? $settled['amount'] : null];

            return [$run, $settled, $used, array_filter($due, fn (?float $amount, string $what) => $amount !== null && $used[$what] !== null, ARRAY_FILTER_USE_BOTH)];
        };
        $lwf = 0.0;
        do {
            $taken = ['pf' => null, 'charges' => null, 'gratuity' => 0.0, 'esi' => null, 'bonus' => null, 'lwf' => $lwf];
            // 2026-12-07: employer ESI inside CTC (esi_employer) is settled as if covered — on the gross pay that is left once it
            // is taken out, as Indian payroll practice tests it — and is 0 when even that gross pay is above the ceiling. The
            // statutory bonus inside CTC goes the same way (2026-12-21).
            $assume = ['esi' => true, 'bonus' => true];
            $tried = [];
            $kept = [];
            for ($pass = 0; $pass < ($follows ? 60 : 20); $pass++) {
                [$run, $settled, $used, $due] = $settle($taken, $assume);
                $open = array_filter($due, fn (float $amount, string $what) => match (true) {
                    // The first time each formula has it on the lines above its own, so an early one (basic from gross_monthly)
                    // read too little of it: once more with one figure for all, also when the last one read what is due.
                    $follows && $taken[$what] === null => true,
                    isset($kept[$what]) => $follows && $amount > $used[$what],
                    default => abs($amount - $used[$what]) >= ($what === 'gratuity' ? 0.01 : 0.005),
                }, ARRAY_FILTER_USE_BOTH);
                if ($open === []) {
                    $above = array_filter($assume, fn (bool $assumed, string $what) => $assumed && $used[$what] !== null && ! $run['covered'][$what], ARRAY_FILTER_USE_BOTH);
                    if ($above !== []) {
                        $assume = array_fill_keys(array_keys($above), false) + $assume;
                        $taken = array_fill_keys(array_keys($above), 0.0) + $taken;
                        [$tried, $kept] = $follows ? [[], []] : [$tried, array_diff_key($kept, $above)];

                        continue;
                    }
                    break;
                }
                foreach ($follows ? $open : array_diff_key($due, $kept) as $what => $amount) {
                    if (isset($kept[$what]) || (($follows || $what !== 'pf') && in_array($amount, $tried[$what] ?? [], true))) {
                        $kept[$what] = true;
                        $amount = max($amount, round((float) $used[$what], 2));
                    }
                    $tried[$what][] = round((float) $used[$what], 2);
                    $taken[$what] = $amount;
                }
            }
            do {
                $givenBack = false;
                foreach ($follows ? array_keys($due) : [] as $what) {
                    if ($used[$what] - $due[$what] < 0.005) {
                        continue;
                    }
                    $trial = $settle($less = [$what => $due[$what]] + $taken, $assume);
                    $more = array_filter($trial[3], fn (float $amount, string $on) => $amount - $trial[2][$on] >= 0.005, ARRAY_FILTER_USE_BOTH);
                    if ($more !== [] || $trial[0]['covered'] !== $run['covered']) {
                        continue;
                    }
                    [$taken, $givenBack] = [$less, true];
                    [$run, $settled, $used, $due] = $trial;
                }
            } while ($givenBack);
            $lwfSetAside = $lwf;
            $lwf = max($lwf, WholeRupees::setAside($run['lwf_year']));
        } while ($comesOff && $lwf > $lwfSetAside);
        $gratuity = isset($kept['gratuity']) ? $taken['gratuity'] : $settled['amount'];
        $rows = $run['rows'];
        $usesPf = $pfInCtc && ($run['usesPf'] || $allInCtc);
        $usesEsi = $run['usesEsi'] || $allInCtc;
        $esi = $run['esi'];
        // Inside CTC, what was taken out (payroll's balancing reads it); otherwise payroll's figure on the breakup.
        $pf = $follows ? ($used['pf'] ?? $run['pf']) : $run['pf'];
        $charges = $used['charges'] ?? $run['charges'];
        $chargesInCtc = $allInCtc && $chargesTaken;
        $bonusSetAside = $bonusInCtc ? (float) ($used['bonus'] ?? ($run['covered']['bonus'] ? $run['bonus_target'] : 0.0)) : 0.0;
        $esiEmployer = $usesEsi && ! $allInCtc ? (float) ($used['esi'] ?? 0.0) : (float) ($used['esi'] ?? $esi['employer'] ?? 0.0);
        foreach ($run['errors'] as $error) {
            $code = strtok($error, ':');
            if (! collect($errors)->contains(fn (string $e) => str_starts_with($e, $code.' ') || str_starts_with($e, $code.':'))) {
                $errors[] = $error;
            }
        }
        $warnings = [...$warnings, ...$run['warnings']];

        $calculated = collect($ordered)->filter(fn ($l) => self::calculated($l['component']))->keyBy(fn ($l) => $l['component']->code);
        $sum = fn (callable $where) => round(collect($rows)->filter(fn ($r) => $r['monthly'] !== null && $where($calculated[$r['code']]['component']))->sum('monthly'), 2);
        $gross = $sum(fn (SalaryComponent $c) => $c->isEarning() && $c->include_in_gross);
        // HROne setup parity BP-2: a structure built from component amounts has its CTC worked out from them (with what the
        // company pays by law), so there is nothing to balance.
        $breakup = round($sum(fn (SalaryComponent $c) => $c->include_in_ctc) + ($usesPf || ($componentsMode && $pfInCtc) ? $pf : 0.0) + ($chargesInCtc ? $charges : 0.0) + ($usesEsi ? $esiEmployer : 0.0) + ($gratuityInCtc ? $gratuity : 0.0) + $lwf + $bonusSetAside, 2);
        if ($componentsMode) {
            $ctcMonthly = $breakup;
        }
        $difference = round($ctcMonthly - $breakup, 2);

        if ($ctcMonthly > 0 && abs($difference) >= 1) {
            $warnings[] = $difference > 0
                ? 'The breakup comes to '.IndianNumber::format($breakup, 2).' a month, '.IndianNumber::format($difference, 2).' less than monthly CTC ('.IndianNumber::format($ctcMonthly, 2).'). Add a balancing component last, e.g. max(0, ctc_monthly - basic - hra - … - pf_employer), or change the formulas.'
                : 'The breakup comes to '.IndianNumber::format($breakup, 2).' a month, '.IndianNumber::format(-$difference, 2).' more than monthly CTC ('.IndianNumber::format($ctcMonthly, 2).'). Reduce a component, cap it with min(…), or check the balancing component.';
        }
        // 2026-12-10: over the CTC because an earning took what was left of ctc_monthly before employer PF, ESI and gratuity
        // came out of it (e.g. HRA = min(0.5*basic, ctc_monthly - basic) when basic has a minimum): name it.
        if (! $componentsMode && $ctcMonthly > 0 && $difference <= -1) {
            $names = collect($ordered)->map(fn ($l) => $l['component']->variableName())->all();
            $last = $this->balancingCode($ordered);
            $early = collect($ordered)->filter(function ($l) use ($names, $last) {
                $component = $l['component'];
                $formula = self::calculated($component) && $component->isEarning() && $component->include_in_ctc && $component->code !== $last
                    ? $component->formulaFor($l['formula_override'] ?? null) : null;
                $used = $formula !== null ? $this->safeVariables($formula) : [];

                return array_intersect($used, ['ctc_monthly', 'ctc_annual']) !== [] && array_intersect($used, array_diff($names, [$component->variableName()])) !== [];
            })->map(fn ($l) => $l['component']->code)->values();
            if ($early->isNotEmpty()) {
                $warnings[] = $early->implode(', ').' '.($early->count() === 1 ? 'takes' : 'take').' what is left of ctc_monthly, leaving nothing for the employer PF, ESI, gratuity or welfare fund inside the CTC: use gross_monthly there in place of ctc_monthly.';
            }
        }
        if ($gratuityInCtc && $gratuity > 0 && $balancing === null) {
            $warnings[] = 'Gratuity is part of CTC for this company, but the structure has no balancing component worked out from CTC to take it from; add one last, e.g. max(0, ctc_monthly - basic - hra - … - pf_employer - gratuity_ctc).';
        }
        if (($comesOff || $bonusInCtc) && ! $componentsMode && $gives === null && $run['gross_used'] === null && ($comesOff ? ($pfInCtc ? $pf : 0.0) + ($chargesTaken ? $charges : 0.0) + $esiEmployer + $lwf : 0.0) + $bonusSetAside > 0) {
            $warnings[] = 'What the company pays by law (PF, ESI, labour welfare fund'.($bonusInCtc ? ', statutory bonus' : '').') is part of CTC, but the structure has no balancing component worked out from CTC to take it from; add one last, e.g. max(0, ctc_monthly - basic - hra - … - pf_employer).';
        }

        $share = null;
        $guardrail = config('humiq.payroll.guardrails.wage_share');
        if (is_array($guardrail) && $gross > 0) {
            $share = round($sum(fn (SalaryComponent $c) => $c->isEarning() && in_array($c->classification, (array) $guardrail['classifications'], true)) / $gross * 100, 1);
            if ($share < (float) $guardrail['min_percent']) {
                $warnings[] = "Basic + DA is {$share}% of gross pay. Under the Code on Wages, 2019 and the other Labour Codes, the part of allowances above {$guardrail['min_percent']}% of total remuneration counts as wages: HumIQ adds it back for PF, ESI and the gratuity provision, so PF and ESI cost more than on basic alone.";
            }
        }

        return [
            'rows' => $rows,
            'totals' => ['ctc_monthly' => $ctcMonthly, 'gross' => $gross, 'deductions' => $sum(fn (SalaryComponent $c) => $c->type === 'deduction'),
                'employer' => $sum(fn (SalaryComponent $c) => $c->type === 'employer_contribution' && $c->include_in_ctc), 'pf_employer' => $pf, 'pf_in_ctc' => $usesPf,
                // Owner, 2026-12-20: the PF administration and EDLI charges, and whether all the company pays by law is in the CTC.
                'pf_charges' => $charges, 'employer_in_ctc' => $allInCtc,
                // Owner, 2026-12-21: the structure's choices — employer PF and its charges over the CTC, and the statutory bonus in it
                // (what is set aside a month, on basic + DA, 0 above the limit).
                'pf_over_ctc' => ! $pfInCtc, 'bonus_in_ctc' => $bonusInCtc,
                // Owner, 2026-12-22: whether the PF charges are part of the CTC this month (the month, the company's PF and the
                // structure's choice for the charges).
                'pf_charges_in_ctc' => $chargesInCtc, 'bonus_set_aside' => $bonusSetAside, 'bonus_wages' => $bonusInCtc ? $run['bonus_wages'] : null,
                'bonus_wage_ceiling' => $bonusRule !== null ? (float) $bonusRule->param('eligibility_ceiling') : null,
                'breakup' => $breakup, 'difference' => $difference, 'wage_share' => $share, 'pf_wages' => $run['pf_wages'],
                'gratuity' => $gratuity, 'gratuity_in_ctc' => $gratuityInCtc, 'gratuity_wages' => $settled['wages'],
                // 2026-12-10: what the formulas read as gross_monthly (payroll reads it from here), or what it would be.
                'gross_monthly' => $run['gross_used'] ?? round($ctcMonthly - ($usesPf ? $pf : 0.0) - ($chargesInCtc ? $charges : 0.0) - ($usesEsi ? $esiEmployer : 0.0) - ($gratuityInCtc ? $gratuity : 0.0) - $lwf - $bonusSetAside, 2),
                // The company's welfare fund inside the CTC: set aside a month, paid in the year, the state.
                'lwf_employer' => $lwf, 'lwf_employer_year' => $run['lwf_year'], 'lwf_state' => $lwfState,
                // 2026-12-07: a full month's employee PF and ESI, and employer ESI.
                'pf_employee' => $pfApplies ? (float) ($this->statutory->contributionsOn((float) $run['pf_wages'], 0.0, $on, $restrict)['pf']['employee'] ?? 0.0) : 0.0,
                'esi_applies' => $esiApplies && $esi !== null, 'esi_covered' => (bool) ($esi['covered'] ?? false), 'esi_employee' => (float) ($esi['employee'] ?? 0.0),
                'esi_employer' => $esiEmployer, 'esi_in_ctc' => $usesEsi, 'esi_wages' => $esi['wages'] ?? null, 'esi_eligibility_wages' => $esi['eligibility_wages'] ?? null,
                'esi_wage_ceiling' => $esi['wage_ceiling'] ?? null, 'esi_employee_rate' => $esi['employee_rate'] ?? null, 'esi_employer_rate' => $esi['employer_rate'] ?? null]
                + ($componentsMode ? ['ctc_mode' => 'components'] : []),
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * The formula guide's worked example: the Standard structure as shipped (not the tenant's edits, so
     * the guide reads the same everywhere) previewed for a sample CTC under today's statutory rules, with
     * each formula worked through, the employee PF and ESI payroll deducts, and a month with loss of pay.
     *
     * @param  array<string, float>  $values  fixed amounts by component code
     * @return array<string, mixed>
     */
    public function example(float $ctcAnnual = 600000, array $values = ['CONV' => 1600], int $days = 30, int $lopDays = 2): array
    {
        $defaults = collect(config('humiq.payroll.defaults'))->keyBy('code');
        $components = collect(CompensationDefaults::STANDARD_COMPONENTS)->filter(fn (string $code) => $defaults->has($code))
            ->mapWithKeys(fn (string $code) => [$code => new SalaryComponent($defaults[$code] + ['is_recurring' => true])]);
        $lines = $components->values()->map(fn (SalaryComponent $component, int $i) => ['component' => $component, 'formula_override' => null, 'sort_order' => ($i + 1) * 10])->all();
        $on = now()->startOfDay();
        $preview = $this->preview($lines, [], ['ctc_annual' => $ctcAnnual, 'values' => $values, 'days' => $days, 'pf_applies' => true, 'pf_restrict_to_ceiling' => true, 'on' => $on]);

        $rows = collect($preview['rows'])->filter(fn (array $row) => $row['monthly'] !== null);
        $known = ['ctc_annual' => $ctcAnnual, 'ctc_monthly' => $preview['totals']['ctc_monthly'], 'days_in_period' => $days, 'paid_days' => $days, 'pf_employer' => $preview['totals']['pf_employer']]
            + $rows->mapWithKeys(fn (array $row) => [strtolower($row['code']) => $row['monthly']])->all();
        $plain = fn (float $value) => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        $working = $rows->filter(fn (array $row) => $row['formula'] !== null)->mapWithKeys(fn (array $row) => [$row['code'] => preg_replace_callback(
            '/\b[a-z_][a-z0-9_]*\b(?!\s*\()/',
            fn (array $m) => array_key_exists($m[0], $known) ? $plain((float) $known[$m[0]]) : $m[0],
            $row['formula'],
        )])->all();

        $wageRows = fn (string $flag) => $rows->filter(fn (array $row) => $components[$row['code']]->isEarning() && $components[$row['code']]->{$flag});
        // PF wages as the preview settled them (under the Labour Codes from 21 Nov 2025); ESI on the same definition.
        $esiRows = $wageRows('esi_applicable');
        $esiWages = CodeWages::inForce($on)
            ? CodeWages::of(round($esiRows->filter(fn (array $row) => CodeWages::isCore($components[$row['code']]->classification, $on))->sum('monthly'), 2), round($esiRows->sum('monthly'), 2), $on)
            : round($esiRows->sum('monthly'), 2);
        $contributions = $this->statutory->contributionsOn((float) ($preview['totals']['pf_wages'] ?? $wageRows('pf_applicable')->sum('monthly')), $esiWages, $on, true);
        $deducted = ($contributions['pf']['employee'] ?? 0.0) + ($contributions['esi']['employee'] ?? 0.0);

        $paidDays = $days - $lopDays;
        $prorated = $rows->filter(fn (array $row) => $components[$row['code']]->is_proratable)->mapWithKeys(fn (array $row) => [$row['code'] => WholeRupees::component($row['monthly'] * $paidDays / $days)]);

        return [
            'on' => $on, 'ctc_annual' => $ctcAnnual, 'values' => $values, 'days' => $days, 'preview' => $preview, 'working' => $working,
            'pf' => $contributions['pf'], 'pf_components' => $wageRows('pf_applicable')->pluck('name')->all(), 'esi' => $contributions['esi'], 'take_home' => round($preview['totals']['gross'] - $preview['totals']['deductions'] - $deducted, 2),
            'lop' => ['lop_days' => $lopDays, 'paid_days' => $paidDays, 'amounts' => $prorated->all(),
                'gross' => round($prorated->filter(fn ($amount, string $code) => $components[$code]->isEarning() && $components[$code]->include_in_gross)->sum(), 2)],
        ];
    }

    /**
     * Owner, 2026-11-28: the component the gratuity provision comes out of when the company keeps gratuity inside CTC —
     * the structure's last earning that is part of CTC and worked out from CTC less other components (the balance to CTC,
     * e.g. SPECIAL = max(0, ctc_monthly - basic - hra - conv - pf_employer)). Null when there is none. The payroll
     * calculator asks the same, so the preview and payroll take it from the same line.
     *
     * @param  list<array{component: SalaryComponent, formula_override?: ?string, sort_order?: int}>  $lines
     */
    public function balancingCode(array $lines): ?string
    {
        $ordered = self::ordered($lines);
        $names = collect($ordered)->map(fn ($l) => $l['component']->variableName())->all();
        $found = null;
        foreach ($ordered as $line) {
            $component = $line['component'];
            if (! self::calculated($component) || ! $component->include_in_ctc || ! $component->isEarning()) {
                continue;
            }
            $formula = $component->formulaFor($line['formula_override'] ?? null);
            $used = $formula !== null ? $this->safeVariables($formula) : [];
            if (array_intersect($used, ['ctc_monthly', 'ctc_annual', 'gross_monthly']) !== [] && array_intersect($used, array_diff($names, [$component->variableName()])) !== []) {
                $found = $component->code;
            }
        }

        return $found;
    }

    /** What the company pays by law, by its name in the totals: what it is called in a note. */
    private const EMPLOYER_COSTS = ['pf_employer' => 'PF', 'pf_charges' => 'PF administration and EDLI charges', 'esi_employer' => 'ESI', 'lwf_employer' => 'labour welfare fund', 'bonus_set_aside' => 'statutory bonus'];

    /**
     * Owner, 2026-12-20: the component that gives up what the company pays by law — the balancing component, or the only
     * earning in the CTC when that is worked out from the CTC, since all that is left of the CTC is that one. Payroll asks
     * the same.
     *
     * @param  list<array{component: SalaryComponent, formula_override?: ?string, sort_order?: int}>  $lines
     */
    public function employerCostCode(array $lines): ?string
    {
        if (($balancing = $this->balancingCode($lines)) !== null) {
            return $balancing;
        }
        $earnings = array_values(array_filter($lines, fn (array $line) => $line['component']->include_in_ctc && $line['component']->isEarning()));
        $formula = count($earnings) === 1 && self::calculated($earnings[0]['component']) ? $earnings[0]['component']->formulaFor($earnings[0]['formula_override'] ?? null) : null;

        return $formula !== null && array_intersect($this->safeVariables($formula), ['ctc_monthly', 'ctc_annual', 'gross_monthly']) !== [] ? $earnings[0]['component']->code : null;
    }

    /**
     * What comes off that component besides its own formula: all the company pays by law that the formula does not take out
     * itself — nothing when it works from gross_monthly, which leaves all of it out. Costs as amounts (the preview's totals) or
     * worked out when asked for. Employer PF and its charges stay where the structure has them over the CTC (`pf_over_ctc`), the
     * charges alone where it has only them over it (`pf_charges_in_ctc` false, 2026-12-22), and all but the statutory bonus in a
     * month before all of it is part of the CTC (`employer_in_ctc` false).
     *
     * @param  array<string, mixed>  $costs  by name (EMPLOYER_COSTS), with the two flags
     * @return array<string, float> the costs to take off, none of them 0
     */
    public function employerCostsOff(string $formula, array $costs): array
    {
        $named = $this->safeVariables($formula);
        if (in_array('gross_monthly', $named, true)) {
            return [];
        }

        $held = array_diff_key(self::EMPLOYER_COSTS, ($costs['pf_over_ctc'] ?? false) ? ['pf_employer' => true, 'pf_charges' => true] : [],
            ($costs['pf_charges_in_ctc'] ?? true) ? [] : ['pf_charges' => true]);
        if (! ($costs['employer_in_ctc'] ?? true)) {
            $held = array_intersect_key($held, ['bonus_set_aside' => true]);
        }

        return array_filter(array_map(fn (mixed $cost) => (float) value($cost), array_diff_key(array_intersect_key($costs, $held), array_flip($named))));
    }

    /**
     * Owner, 2026-12-20: which of the schemes the company pays for apply to an employee on a date, as payroll decides it — the
     * country, the establishment or company, and the employee's own switches — for a preview of their breakup.
     *
     * @return array{pf_applies: bool, esi_applies: bool, esi_disability: bool, esi_relief_from: ?CarbonInterface, lwf_state: ?string}
     */
    public static function statutoryInputs(Employee $employee, CarbonInterface $on, ?StatutoryContext $context = null): array
    {
        $employee->loadMissing('statutoryDetail');
        $context ??= app(SalaryProposalPreview::class)->contextOn($employee, $on);
        $detail = $employee->statutoryDetail;

        return [
            'pf_applies' => StatutoryEngine::schemeApplies('EPF', $context, $detail), 'esi_applies' => StatutoryEngine::schemeApplies('ESI', $context, $detail),
            // 2026-12-07: the disability ceiling and the employer's relief, so employer ESI settles as payroll works it out.
            'esi_disability' => (bool) $detail?->isPersonWithDisability($on), 'esi_relief_from' => $detail?->esi_relief_from,
            'lwf_state' => StatutoryEngine::lwfStateFor($context, $detail),
        ];
    }

    /** Whether payroll calculates the component from the structure (statutory lines and one-offs are not). */
    public static function calculated(SalaryComponent $component): bool
    {
        return ! $component->is_statutory && $component->calculation_method !== 'statutory' && ! $component->isInput() && $component->is_recurring && in_array($component->type, SalaryComponent::TYPES, true);
    }

    /** Lines in calculation order: sort order, ties in the order given (as the structure's lines are read). */
    private static function ordered(array $lines): array
    {
        $indexed = array_values($lines);
        $keys = array_keys($indexed);
        usort($keys, fn (int $a, int $b) => [(int) ($indexed[$a]['sort_order'] ?? 0), $a] <=> [(int) ($indexed[$b]['sort_order'] ?? 0), $b]);

        return array_map(fn (int $k) => $indexed[$k], $keys);
    }

    private static function closest(string $name, array $known): ?string
    {
        $best = null;
        $distance = PHP_INT_MAX;
        foreach (array_unique($known) as $candidate) {
            $d = levenshtein($name, $candidate);
            if ($d < $distance) {
                [$best, $distance] = [$candidate, $d];
            }
        }

        return $distance <= max(2, intdiv(strlen($name), 4)) ? $best : null;
    }
}
