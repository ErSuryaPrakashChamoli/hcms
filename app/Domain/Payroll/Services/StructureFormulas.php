<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Compensation\Services\CompensationDefaults;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Payroll\Support\FormulaVariables;
use App\Domain\Payroll\Support\WholeRupees;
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
 * used for balancing to CTC (pf_employer, esi_employer) and a full month's employee PF and ESI are shown.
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

            // 2026-12-10: gross_monthly already leaves out employer PF, employer ESI and the gratuity provision.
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
     * other line of the structure that is part of CTC, and less the employer PF estimate when the structure has PF wages.
     * Owner, 2026-12-07: with $esiInCtc, less the employer ESI estimate too when the structure has ESI wages.
     *
     * @param  list<array{component: SalaryComponent, formula_override?: ?string, sort_order?: int}>  $lines
     */
    public function balancingFormula(array $lines, SalaryComponent $balancing, bool $esiInCtc = false): string
    {
        $ordered = self::ordered($lines);
        $others = collect($ordered)->filter(fn ($l) => self::calculated($l['component']) && $l['component']->include_in_ctc && $l['component']->code !== $balancing->code)
            ->map(fn ($l) => $l['component']->variableName())->values()->all();
        $pf = collect($ordered)->contains(fn ($l) => self::calculated($l['component']) && $l['component']->pf_applicable && $l['component']->type === 'earning');
        $esi = $esiInCtc && collect($ordered)->contains(fn ($l) => self::calculated($l['component']) && $l['component']->type === 'earning'
            && ($l['component']->esi_applicable || $l['component']->esi_eligibility_wages));

        return 'max(0, '.implode(' - ', ['ctc_monthly', ...$others, ...($pf ? ['pf_employer'] : []), ...($esi ? ['esi_employer'] : [])]).')';
    }

    /**
     * HROne setup parity BP-2 ("disable CTC"): the annual CTC a structure built from component amounts gives an employee:
     * twelve times the monthly lines that are part of CTC plus the employer PF estimate on their PF wages (when PF
     * applies), under the statutory rules in force on the date.
     *
     * @param  list<array{component: SalaryComponent, formula_override?: ?string, sort_order?: int}>  $lines
     * @param  array<string, float|int|string>  $parameters
     * @param  array<string, mixed>  $values  monthly amounts and inputs by component code
     * @param  array<string, mixed>  $attributes  the employee's formula values (FormulaVariables::EMPLOYEE)
     */
    public function componentsCtc(array $lines, array $parameters, array $values, array $attributes, CarbonInterface $on, bool $pfApplies): float
    {
        $preview = $this->preview($lines, $parameters, ['ctc_mode' => 'components', 'values' => $values, 'attributes' => $attributes, 'on' => $on, 'pf_applies' => $pfApplies, 'pf_restrict_to_ceiling' => true]);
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
     * @param  array{ctc_annual?: float|int|string|null, variable_target_annual?: float|int|string|null, values?: array<string, mixed>, attributes?: array<string, mixed>, days?: int|string|null, pf_applies?: bool, pf_restrict_to_ceiling?: bool, esi_applies?: bool, esi_disability?: bool, esi_relief_from?: mixed, on?: mixed}  $inputs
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
        $balancing = $gratuityInCtc ? $this->balancingCode($ordered) : null;
        $gratuityRate = $this->statutory->gratuityRateOn($on);
        // Owner, 2026-12-10: gross_monthly is the CTC less what the employer pays inside it — employer PF, employer ESI when
        // the structure keeps it inside CTC (a formula takes esi_employer out) and the gratuity provision when the company
        // keeps it inside CTC — settled over the passes below with them. Payroll reads the settled figure.
        $esiInCtc = collect($ordered)->contains(fn ($l) => self::calculated($l['component']) && ($f = $l['component']->formulaFor($l['formula_override'] ?? null)) !== null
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

        $evaluate = function (float $gratuity, ?float $pfFixed = null, ?float $esiFixed = null, bool $esiAssume = true) use ($ordered, $inputNames, $pfWagesOf, $pfApplies, $esiOf, $on, $restrict, $ctcAnnual, $ctcMonthly, $inputs, $days, $attributes, $parameters, $values, $balancing, $gratuityInCtc, $esiInCtc): array {
            $full = [];
            $errors = [];
            $warnings = [];
            $pfUsed = null;
            $esiUsed = null;
            $grossUsed = null;
            $pfEmployer = function () use (&$full, $pfWagesOf, $pfApplies, $on, $restrict, $pfFixed): float {
                return $pfFixed ?? ($pfApplies ? $this->statutory->employerPfOn($pfWagesOf($full), $on, $restrict) : 0.0);
            };
            // First pass: on the lines above, as if covered; later passes on the whole breakup (settled below).
            $esiEmployer = function () use (&$full, $esiOf, $esiFixed): float {
                return $esiFixed ?? (float) ($esiOf($full, true)['employer'] ?? 0.0);
            };
            $resolve = function (string $name) use (&$full, &$pfUsed, &$esiUsed, &$grossUsed, $pfEmployer, $esiEmployer, $ctcAnnual, $ctcMonthly, $inputs, $days, $attributes, $parameters, $values, $inputNames, $gratuity, $gratuityInCtc, $esiInCtc) {
                return match (true) {
                    array_key_exists($name, $full) => $full[$name],
                    isset($inputNames[$name]) => $values[strtoupper($name)] ?? 0.0,
                    $name === 'ctc_annual' => $ctcAnnual,
                    $name === 'ctc_monthly' => $ctcMonthly,
                    $name === 'gross_monthly' => $grossUsed = round($ctcMonthly - ($pfUsed = $pfEmployer()) - ($esiInCtc ? ($esiUsed = $esiEmployer()) : 0.0) - ($gratuityInCtc ? $gratuity : 0.0), 2),
                    $name === 'variable_target_annual' => (float) ($inputs['variable_target_annual'] ?? 0),
                    in_array($name, ['days_in_period', 'paid_days'], true) => (float) $days,
                    in_array($name, ['lop_days', 'overtime_minutes', 'overtime_hours'], true) => 0.0,
                    $name === 'pf_employer' => $pfUsed = $pfEmployer(),
                    $name === 'esi_employer' => $esiUsed = $esiEmployer(),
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
                        .(array_key_exists($component->code, $values) ? ' (sample '.number_format($values[$component->code], 2).')' : '')] + $row;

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
                    $warnings[] = "{$component->code} works out to ".number_format($amount, 2).' and is paid as 0: payroll never pays a negative component. Wrap the formula in max(0, …) if that is intended.';
                }
                // Owner, 2026-12-11: a whole rupee, never negative (WholeRupees), before later formulas read it.
                $amount = WholeRupees::component($amount);
                if ($component->code === $balancing && $gratuity > 0 && $formula !== null && array_intersect(['gratuity_ctc', 'gross_monthly'], $this->safeVariables($formula)) === []) {
                    $amount = WholeRupees::component($amount - $gratuity);
                    $row['note'] = 'Less the gratuity provision of '.number_format($gratuity, 2).' a month: gratuity is part of CTC for this company.';
                }
                $full[$component->variableName()] = $amount;
                if ($formula === null && ! array_key_exists($component->code, $values)) {
                    $row['note'] = 'Fixed amount set on each employee’s compensation; enter a sample value to include it';
                }
                $rows[] = ['monthly' => $amount, 'annual' => round($amount * 12, 2)] + $row;
            }

            // Employer PF on the whole breakup's PF wages (what formulas used may be from an earlier pass or the lines above).
            $pfWages = $pfWagesOf($full);

            return ['rows' => $rows, 'usesPf' => $usesPf, 'pf_used' => $pfUsed, 'pf_wages' => $pfWages, 'gross_used' => $grossUsed,
                'pf' => $pfApplies ? $this->statutory->employerPfOn($pfWages, $on, $restrict) : 0.0, 'errors' => $errors, 'warnings' => $warnings,
                'usesEsi' => $usesEsi, 'esi_used' => $esiUsed, 'esi' => $esiOf($full),
                'esi_target' => $esiAssume ? (float) ($esiOf($full, true)['employer'] ?? 0.0) : 0.0];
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
        $gratuity = 0.0;
        $pfFixed = null;
        // 2026-12-07: employer ESI inside CTC (esi_employer) is settled as if covered — on the gross pay that is left once it
        // is taken out, as Indian payroll practice tests it — and is 0 when even that gross pay is above the ceiling. A
        // rupee's rounding that flips between two amounts keeps the higher one, so the CTC is never exceeded.
        $esiFixed = null;
        $esiAssume = true;
        $esiFrozen = false;
        $esiTried = [];
        // Whole rupees: a rupee more gross pay can add a rupee of gratuity that takes it back off, so inside CTC the
        // provision can flip between two amounts too; it keeps the higher one (the lower gross pay) and reports what it
        // took off, so payroll's balancing takes off the same.
        $gratuityTried = [];
        $gratuityFrozen = false;
        for ($pass = 0; $pass < 20; $pass++) {
            $run = $evaluate($gratuity, $pfFixed, $esiFixed, $esiAssume);
            $settled = $provision($run['rows']);
            // gross_monthly takes employer PF on the whole breakup, under the Labour Codes or not.
            $pfSettled = (! $codeOn && $run['gross_used'] === null) || $run['pf_used'] === null || abs($run['pf_used'] - $run['pf']) < 0.005;
            $gratuitySettled = ! $gratuityInCtc || $gratuityFrozen || abs($settled['amount'] - $gratuity) < 0.01;
            $esiSettled = $run['esi_used'] === null || $esiFrozen || abs($run['esi_used'] - $run['esi_target']) < 0.005;
            if ($pfSettled && $gratuitySettled && $esiSettled) {
                if ($run['esi_used'] !== null && $esiAssume && ! ($run['esi']['covered'] ?? false)) {
                    [$esiAssume, $esiFixed, $esiFrozen] = [false, 0.0, false];

                    continue;
                }
                break;
            }
            if (($codeOn || $run['gross_used'] !== null) && $run['pf_used'] !== null) {
                $pfFixed = $run['pf'];
            }
            if ($gratuityInCtc && ! $gratuityFrozen) {
                if (in_array($settled['amount'], $gratuityTried, true)) {
                    [$gratuity, $gratuityFrozen] = [max($gratuity, $settled['amount']), true];
                } else {
                    $gratuityTried[] = $gratuity;
                    $gratuity = $settled['amount'];
                }
            }
            if ($run['esi_used'] !== null && ! $esiFrozen) {
                $target = round((float) $run['esi_target'], 2);
                if (in_array($target, $esiTried, true)) {
                    [$esiFixed, $esiFrozen] = [max($target, round((float) $run['esi_used'], 2)), true];
                } else {
                    $esiTried[] = round((float) $run['esi_used'], 2);
                    $esiFixed = $target;
                }
            }
        }
        $gratuity = $gratuityFrozen ? $gratuity : $settled['amount'];
        $rows = $run['rows'];
        $usesPf = $run['usesPf'];
        $usesEsi = $run['usesEsi'];
        $esi = $run['esi'];
        // Inside CTC, what the formulas took out (payroll's balancing reads it); otherwise payroll's figure on the breakup.
        $esiEmployer = $usesEsi ? (float) ($run['esi_used'] ?? 0.0) : (float) ($esi['employer'] ?? 0.0);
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
        $pf = $run['pf'];
        // HROne setup parity BP-2: a structure built from component amounts has its CTC worked out from them (with the
        // employer PF estimate), so there is nothing to balance.
        $breakup = round($sum(fn (SalaryComponent $c) => $c->include_in_ctc) + ($usesPf || $componentsMode ? $pf : 0.0) + ($usesEsi ? $esiEmployer : 0.0) + ($gratuityInCtc ? $gratuity : 0.0), 2);
        if ($componentsMode) {
            $ctcMonthly = $breakup;
        }
        $difference = round($ctcMonthly - $breakup, 2);

        if ($ctcMonthly > 0 && abs($difference) >= 1) {
            $warnings[] = $difference > 0
                ? 'The breakup comes to '.number_format($breakup, 2).' a month, '.number_format($difference, 2).' less than monthly CTC ('.number_format($ctcMonthly, 2).'). Add a balancing component last, e.g. max(0, ctc_monthly - basic - hra - … - pf_employer), or change the formulas.'
                : 'The breakup comes to '.number_format($breakup, 2).' a month, '.number_format(-$difference, 2).' more than monthly CTC ('.number_format($ctcMonthly, 2).'). Reduce a component, cap it with min(…), or check the balancing component.';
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
                $warnings[] = $early->implode(', ').' '.($early->count() === 1 ? 'takes' : 'take').' what is left of ctc_monthly, leaving nothing for the employer PF, ESI or gratuity inside the CTC: use gross_monthly there in place of ctc_monthly.';
            }
        }
        if ($gratuityInCtc && $gratuity > 0 && $balancing === null) {
            $warnings[] = 'Gratuity is part of CTC for this company, but the structure has no balancing component worked out from CTC to take it from; add one last, e.g. max(0, ctc_monthly - basic - hra - … - pf_employer - gratuity_ctc).';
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
                'breakup' => $breakup, 'difference' => $difference, 'wage_share' => $share, 'pf_wages' => $run['pf_wages'],
                'gratuity' => $gratuity, 'gratuity_in_ctc' => $gratuityInCtc, 'gratuity_wages' => $settled['wages'],
                // 2026-12-10: what the formulas read as gross_monthly (payroll reads it from here), or what it would be.
                'gross_monthly' => $run['gross_used'] ?? round($ctcMonthly - ($usesPf ? $pf : 0.0) - ($usesEsi ? $esiEmployer : 0.0) - ($gratuityInCtc ? $gratuity : 0.0), 2),
                // 2026-12-07: a full month's employee PF and ESI, and employer ESI (inside CTC when a formula takes it out).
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

    /**
     * 2026-12-07: the preview's ESI inputs for an employee on a date — their ESI switch, the disability ceiling and the
     * employer's relief — so an employee's breakup settles employer ESI inside CTC as payroll does.
     *
     * @return array{esi_applies: bool, esi_disability: bool, esi_relief_from: ?CarbonInterface}
     */
    public static function esiInputs(?EmployeeStatutoryDetail $detail, CarbonInterface|string $on): array
    {
        return ['esi_applies' => (bool) ($detail?->esic_applicable ?? true), 'esi_disability' => (bool) $detail?->isPersonWithDisability($on), 'esi_relief_from' => $detail?->esi_relief_from];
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
