<?php

namespace App\Domain\Compliance\Support;

use App\Support\Money\IndianNumber;

/**
 * Owner, 2026-11-29 ("what if the law changes — how can I modify it"): a statutory rule version's parameters in plain
 * words, so a platform administrator changes them in a normal form instead of JSON. One place says, for every parameter
 * a rule pack uses, what it is called, what kind of value it holds (a rate shown as a percentage, a rupee amount, months,
 * slabs, …) and how to show it; the Filament form (App\Filament\Support\Compliance\RuleParameterFields), the parameters
 * view, the review of a change and the checks before a version is published all read it.
 *
 * Paths are dotted ("employee_rate", "new.slabs", "month_slabs.3"). A parameter it does not know is still shown and
 * kept, with its key as the label.
 */
final class RuleParameters
{
    public const MONTHS = [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'];

    /** Rule codes and their names. */
    public const CODES = ['EPF' => 'Provident fund (EPF)', 'ESI' => 'ESI', 'PT' => 'Professional tax', 'LWF' => 'Labour welfare fund', 'GRATUITY' => 'Gratuity', 'CODE_WAGES' => 'Wages under the Labour Codes', 'TDS' => 'Income tax (TDS)', 'BONUS' => 'Bonus'];

    /** The currency a country's rule amounts are in: ₹ for India, the ISO code elsewhere. */
    private const CURRENCY = ['IN' => '₹', 'AE' => 'AED'];

    /** Its whole unit, for rounding choices ("to the nearest dirham"). */
    private const UNIT = ['IN' => 'rupee', 'AE' => 'dirham'];

    /** The country whose currency amounts are shown in while a rule of it is shown (inCurrencyOf()). */
    private static string $country = 'IN';

    /**
     * Parameter key → [label, kind, help]. Kinds: rate (a fraction shown as %), money (₹; blank = no limit), number,
     * months (list of month numbers), periods (list of [from month, to month]), slabs (list of rows, see SLABS), choice
     * (see CHOICES), text, bool, classes (pay classifications), tags (list of words), group (nested parameters),
     * month_groups (nested slabs by month number).
     */
    private const KEYS = [
        // EPF
        'employee_rate' => ['Employee contribution', 'rate', null],
        'employer_rate' => ['Employer contribution', 'rate', null],
        'eps_rate' => ['Pension (EPS) part of the employer’s share', 'rate', null],
        'eps_wage_ceiling' => ['Pension (EPS) wage ceiling (₹ a month)', 'money', null],
        'wage_ceiling' => ['Wage ceiling (₹ a month)', 'money', null],
        'edli_rate' => ['EDLI (insurance) rate', 'rate', null],
        'edli_wage_ceiling' => ['EDLI wage ceiling (₹ a month)', 'money', null],
        'admin_rate' => ['Administration charge', 'rate', null],
        'admin_minimum' => ['Minimum administration charge (₹ a month)', 'money', null],
        'admin_minimum_without_members' => ['Minimum administration charge with no contributing member (₹ a month)', 'money', null],
        'admin_minimum_scope' => ['The minimum administration charge applies', 'choice', 'Per establishment on the PF challan (EPFO), or per employee as earlier versions did.'],
        'round' => ['Rounding of contributions', 'choice', null],
        'change_within_month' => ['When this version starts inside a wage month', 'choice', 'Split by days: the days before it on the earlier version’s ceilings, the rest on this one, each on day-proportionate wages (EPFO, September 2026).'],
        // ESI
        'contribution_periods' => ['Contribution periods', 'periods', 'Each period runs from the first month to the last; coverage is fixed for a period.'],
        'disability_wage_ceiling' => ['Wage ceiling for a person with a disability (₹ a month)', 'money', null],
        'employee_exempt_daily_average_wage' => ['No employee share at an average daily wage up to (₹)', 'money', 'The employer’s share is still paid.'],
        'daily_wage_divisor' => ['Average daily wage = the month’s wages ÷', 'number', '26 for monthly-rated staff (SS (Central) Rules r.2(1)(h)).'],
        'continue_to_period_end' => ['Once covered, contributions continue to the end of the contribution period', 'bool', null],
        'disability_employer_relief_years' => ['No employer share for a person with disability for (years)', 'number', 'From the date ESIC’s relief starts; borne by the Central Government.'],
        // PT
        'basis' => ['Slabs are on', 'choice', null],
        'slabs' => ['Slabs', 'slabs', 'One row per band, lowest first. Leave “up to” blank on the last row for “and above”.'],
        'february_amount' => ['February amount (₹, in place of the top slab)', 'money', 'Leave blank when February is like any other month.'],
        'march_amount' => ['March amount (₹, in place of the top slab)', 'money', 'Leave blank when March is like any other month.'],
        'female_exempt_upto' => ['Women exempt up to a salary of (₹ a month)', 'money', 'Leave blank when there is no such exemption.'],
        'deduction_months' => ['Deducted from the salary of', 'months', null],
        'month_slabs' => ['Different slabs in particular months', 'month_groups', null],
        'min_annual_salary' => ['Charged only above a yearly salary of (₹)', 'group', null],
        'exempt_above_age' => ['Exempt above the age of (years)', 'number', 'Leave blank when there is no such exemption.'],
        'exempt_max_annual_income' => ['Age exemption only up to a yearly salary of (₹)', 'money', 'Leave blank when the exemption has no income limit.'],
        // LWF
        'months' => ['Collected with the salary of', 'months', null],
        'employee_amount' => ['Employee (₹ each time)', 'money', null],
        'employer_amount' => ['Employer (₹ each time)', 'money', null],
        'employee_cap' => ['Employee at most (₹ each time)', 'money', null],
        'employer_multiplier' => ['Employer pays this many times the employee’s share', 'number', null],
        'wage_floor' => ['Only above wages of (₹ a month)', 'money', 'Leave blank for no lower limit.'],
        // Gratuity
        'rate' => ['Provision a month (share of wages)', 'rate', '15/26 of a month’s wages a year, a twelfth a month ≈ 4.81%.'],
        'minimum_years' => ['Minimum continuous service (years)', 'number', null],
        'fixed_term_minimum_years' => ['Minimum service on a fixed-term contract (years)', 'number', 'Leave blank when the general minimum applies.'],
        'ceiling' => ['Ceiling (₹)', 'money', null],
        // Labour Code wages
        'core' => ['Counted in full as wages', 'classes', 'Pay classifications that are wages in full (basic, DA, retaining allowance under the Codes).'],
        'share' => ['Other pay is added back above this share of total pay', 'rate', 'One-half (50%) under the Codes.'],
        // Income tax
        'new' => ['New tax regime', 'group', null],
        'old' => ['Old tax regime', 'group', null],
        'standard_deduction' => ['Standard deduction (₹ a year)', 'money', null],
        'rebate_income_limit' => ['Rebate (s.87A) up to an income of (₹)', 'money', null],
        'rebate_max' => ['Rebate at most (₹)', 'money', null],
        'marginal_relief' => ['Marginal relief on the rebate', 'bool', null],
        'allow_chapter_via' => ['Chapter VI-A deductions allowed', 'tags', null],
        'limits' => ['Deduction limits (₹ a year)', 'group', null],
        'hra_exempt' => ['HRA exemption allowed', 'bool', null],
        'cess_rate' => ['Health and education cess', 'rate', null],
        'surcharge' => ['Surcharge', 'slabs', null],
        'surcharge_new_regime_cap' => ['Surcharge at most (new regime)', 'rate', null],
        'surcharge_marginal_relief' => ['Marginal relief on surcharge', 'bool', null],
        'slabs_senior' => ['Slabs, age 60 to 79', 'slabs', null],
        'slabs_super_senior' => ['Slabs, age 80 or more', 'slabs', null],
        'legal_basis' => ['Legal basis', 'group', null],
        'deduction_trigger' => ['Tax deducted on', 'text', null],
        'house_property_interest_limit' => ['Home-loan interest on the home lived in, at most (₹ a year)', 'money', 'Income-tax Act, 2025 s.22(2) (s.24(b) of the 1961 Act). Leave out in a regime that allows none.'],
        'house_property_loss_setoff_limit' => ['House-property loss set off against salary, at most (₹ a year)', 'money', 'Income-tax Act, 2025 s.109(1)(b).'],
        'section_labels' => ['Names of sections and forms shown to people', 'group', 'From the Income-tax Act, 2025; years without them show the 1961 Act’s names. Names only: no amount.'],
        // Bonus
        'eligibility_ceiling' => ['Eligible up to wages of (₹ a month)', 'money', null],
        'calculation_ceiling' => ['Calculated on wages of at most (₹ a month)', 'money', null],
        'minimum_rate' => ['Minimum bonus', 'rate', null],
        'maximum_rate' => ['Maximum bonus', 'rate', null],
        'minimum_amount' => ['Minimum bonus (₹ a year)', 'money', null],
        'minimum_days' => ['Minimum days worked in the year', 'number', null],
        'payment_within_months' => ['Paid within (months after the year)', 'number', null],
        'applicability_min_persons' => ['Applies with at least (persons employed)', 'number', null],
    ];

    /** The order parameters are shown in, per rule (MySQL keeps JSON keys in its own order); others follow. */
    private const ORDER = [
        'EPF' => ['employee_rate', 'employer_rate', 'eps_rate', 'wage_ceiling', 'eps_wage_ceiling', 'edli_rate', 'edli_wage_ceiling', 'admin_rate', 'admin_minimum', 'admin_minimum_without_members', 'admin_minimum_scope', 'round', 'change_within_month'],
        'ESI' => ['employee_rate', 'employer_rate', 'wage_ceiling', 'disability_wage_ceiling', 'employee_exempt_daily_average_wage', 'daily_wage_divisor', 'continue_to_period_end', 'disability_employer_relief_years', 'round', 'contribution_periods'],
        'PT' => ['basis', 'slabs', 'deduction_months', 'february_amount', 'march_amount', 'month_slabs', 'female_exempt_upto', 'min_annual_salary', 'new', 'old', 'exempt_above_age', 'exempt_max_annual_income'],
        'LWF' => ['months', 'employee_amount', 'employer_amount', 'employee_rate', 'employee_cap', 'employer_multiplier', 'slabs', 'wage_floor', 'wage_ceiling'],
        'GRATUITY' => ['rate', 'minimum_years', 'fixed_term_minimum_years', 'ceiling'],
        'CODE_WAGES' => ['core', 'share'],
        'TDS' => ['legal_basis', 'deduction_trigger', 'new', 'old', 'slabs', 'slabs_senior', 'slabs_super_senior', 'standard_deduction', 'rebate_income_limit', 'rebate_max', 'marginal_relief', 'allow_chapter_via', 'limits', 'hra_exempt', 'house_property_interest_limit', 'house_property_loss_setoff_limit', 'cess_rate', 'surcharge', 'surcharge_new_regime_cap', 'surcharge_marginal_relief', 'section_labels'],
    ];

    /** What a blank (null) amount means, by parameter. */
    private const EMPTY = [
        'wage_ceiling' => 'No limit', 'february_amount' => 'Same as other months', 'march_amount' => 'Same as other months',
        'female_exempt_upto' => 'No exemption', 'wage_floor' => 'No lower limit', 'employee_cap' => 'No limit', 'exempt_above_age' => 'No exemption', 'exempt_max_annual_income' => 'No limit',
        'fixed_term_minimum_years' => 'The general minimum', 'disability_wage_ceiling' => 'Same as everyone', 'employee_exempt_daily_average_wage' => 'No exemption',
    ];

    /** Choice parameters: value → label. */
    private const CHOICES = [
        'round' => ['nearest' => 'To the nearest rupee', 'ceil' => 'Up to the next rupee', 'floor' => 'Down to the rupee', 'none' => 'Not rounded'],
        'admin_minimum_scope' => ['establishment' => 'Per establishment (PF challan)', 'employee' => 'Per employee'],
        'change_within_month' => ['whole_month' => 'The whole month on the version in force on its last day', 'split_by_days' => 'Split the month by days between the two versions'],
        'basis' => ['monthly' => 'The monthly salary', 'half_yearly' => 'The half-year’s salary (deducted twice a year)', 'annual' => 'The yearly salary'],
    ];

    /**
     * Slab columns by rule and parameter: [label, kind]; money_upper is a rupee limit that may be blank ("and above").
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function columns(string $code, string $path, array $payload = [], int $width = 2): array
    {
        $key = self::key($path);
        $period = match ($payload['basis'] ?? 'monthly') {
            'annual' => 'a year', 'half_yearly' => 'a half-year', default => 'a month',
        };
        $columns = match (true) {
            $code === 'PT' => [["Salary up to (₹ {$period})", 'money_upper'], ['Tax (₹)', 'money']],
            $code === 'LWF' => [['Wages up to (₹ a month)', 'money_upper'], ['Employee (₹)', 'money'], ['Employer (₹)', 'money']],
            $code === 'TDS' && $key === 'surcharge' => [['Income up to (₹)', 'money_upper'], ['Surcharge', 'rate']],
            $code === 'TDS' => [['Income up to (₹)', 'money_upper'], ['Tax rate', 'rate']],
            default => [['Up to', 'money_upper'], ['Amount', 'number']],
        };
        for ($i = count($columns); $i < $width; $i++) {
            $columns[] = ['Column '.($i + 1), 'number'];
        }

        return array_map(fn (array $c) => [self::localise($c[0]), $c[1]], array_slice($columns, 0, max($width, 1)));
    }

    /**
     * Owner, 2026-11-29 (the UAE pension's amounts showed ₹): shows a rule's amounts in its country's currency while
     * $show runs — ₹ in Indian grouping for India ("₹20,00,000"), the currency code elsewhere ("AED 70,000") — labels and
     * form prefixes too ("Wage ceiling (AED a month)"). Wrap every place that shows one rule's parameters.
     *
     * @template T
     *
     * @param  callable(): T  $show
     * @return T
     */
    public static function inCurrencyOf(?string $jurisdiction, callable $show): mixed
    {
        $previous = self::$country;
        self::$country = strtoupper(filled($jurisdiction) ? (string) $jurisdiction : 'IN');
        try {
            return $show();
        } finally {
            self::$country = $previous;
        }
    }

    /** The mark amounts are shown with: ₹, or a currency code (AED). */
    public static function currency(): string
    {
        return self::CURRENCY[self::$country] ?? self::$country;
    }

    /** An amount in the currency being shown: "₹25,000" (Indian grouping) or "AED 70,000". */
    public static function money(float $amount): string
    {
        if (self::$country === 'IN') {
            return self::inr($amount);
        }
        $formatter = new \NumberFormatter('en', \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, floor($amount) == $amount ? 0 : 2);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, floor($amount) == $amount ? 0 : 2);

        return self::currency().' '.$formatter->format($amount);
    }

    /** A label or help text written in rupees, in the currency being shown. */
    private static function localise(?string $text): ?string
    {
        return $text === null || self::$country === 'IN' ? $text : str_replace(['₹', 'rupee'], [self::currency(), self::UNIT[self::$country] ?? 'whole unit'], $text);
    }

    /** @return array{label: string, kind: string, help: ?string, options: array<string, string>} */
    public static function spec(string $code, string $path, mixed $value = null): array
    {
        $key = self::key($path);
        $parent = str_contains($path, '.') ? self::key(substr($path, 0, strrpos($path, '.'))) : null;
        if ($parent === 'month_slabs') {
            return ['label' => self::MONTHS[(int) $key] ?? $key, 'kind' => 'slabs', 'help' => null, 'options' => []];
        }
        if ($parent === 'min_annual_salary') {
            return ['label' => ['new' => 'New tax regime', 'old' => 'Old tax regime'][$key] ?? $key, 'kind' => 'money', 'help' => null, 'options' => []];
        }
        if ($parent === 'limits') {
            return match (true) {
                $key === '80CCD2_rate' => ['label' => 'Employer NPS (80CCD(2)) up to this share of basic + DA', 'kind' => 'rate', 'help' => null, 'options' => []],
                is_array($value) => ['label' => 'Section '.$key, 'kind' => 'group', 'help' => null, 'options' => []],
                default => ['label' => 'Section '.$key, 'kind' => 'money', 'help' => null, 'options' => []],
            };
        }
        if ($parent === 'section_labels') {
            $names = ['act' => 'The Act', 'chapter' => 'Chapter of deductions', 'HRA' => 'House rent allowance', '24B' => 'Home-loan interest (24(b))', 'other_income' => 'Other income reported to the employer',
                'declaration_form' => 'Employee’s statement of claims', 'declaration_rule' => 'Rule for that statement', 'previous_employer_form' => 'Salary from another employer', 'certificate_form' => 'Salary TDS certificate'];

            return ['label' => $names[$key] ?? 'Section '.$key.' (1961 Act)', 'kind' => 'text', 'help' => null, 'options' => []];
        }
        if ($parent === '80D') {
            $labels = ['self_family' => 'Self, spouse and children (₹)', 'self_family_senior' => 'Self, spouse and children, aged 60 or more (₹)', 'parents' => 'Parents (₹)',
                'parents_senior' => 'Parents who are senior citizens (₹)', 'checkup' => 'Preventive check-up, within these (₹)'];

            return ['label' => $labels[$key] ?? $key, 'kind' => 'money', 'help' => null, 'options' => []];
        }
        [$label, $kind, $help] = self::KEYS[$key] ?? [ucfirst(str_replace('_', ' ', (string) $key)), self::guess($value), null];
        if ($code === 'LWF' && $key === 'wage_ceiling') {
            [$label, $help] = ['Only up to wages of (₹ a month)', 'Leave blank for no upper limit.'];
        }
        if ($code === 'PT' && $key === 'slabs') {
            $help = 'One row per band, lowest first. Leave “salary up to” blank on the last row for “and above”.';
        }

        return ['label' => self::localise($label), 'kind' => $kind, 'help' => self::localise($help), 'options' => array_map(fn (string $option) => self::localise($option), self::CHOICES[$key] ?? [])];
    }

    /**
     * The payload's parameters in the order they are shown (ORDER for the rule, then the rest as they come).
     *
     * @return array<int|string, mixed>
     */
    public static function ordered(string $code, array $payload): array
    {
        if (array_is_list($payload)) {
            return $payload;
        }
        $order = array_flip(self::ORDER[$code] ?? array_keys(self::KEYS));
        $keys = array_keys($payload);
        usort($keys, fn ($a, $b) => [$order[$a] ?? PHP_INT_MAX, array_search($a, array_keys($payload), true)] <=> [$order[$b] ?? PHP_INT_MAX, array_search($b, array_keys($payload), true)]);

        return array_combine($keys, array_map(fn ($k) => $payload[$k], $keys));
    }

    /**
     * Every parameter as a row of plain text, nested groups opened out ("New tax regime › Slabs").
     *
     * @return list<array{path: string, label: string, text: string}>
     */
    public static function rows(string $code, array $payload, string $prefix = '', string $labelPrefix = ''): array
    {
        $rows = [];
        foreach (self::ordered($code, $payload) as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $spec = self::spec($code, $path, $value);
            $label = $labelPrefix.$spec['label'];
            if (in_array($spec['kind'], ['group', 'month_groups'], true) && is_array($value)) {
                $rows = [...$rows, ...self::rows($code, $value, $path, $label.' › ')];

                continue;
            }
            $rows[] = ['path' => $path, 'label' => $label, 'text' => self::describe($code, $path, $value, $payload)];
        }

        return $rows;
    }

    /** One parameter in plain words: "12%", "₹25,000", "No limit", "June and December", "up to ₹7,500: ₹0 · …". */
    public static function describe(string $code, string $path, mixed $value, array $payload = []): string
    {
        $spec = self::spec($code, $path, $value);

        return match ($spec['kind']) {
            'rate' => is_numeric($value) ? self::percent((float) $value) : 'Not set',
            'money' => is_numeric($value) ? self::money((float) $value) : (self::EMPTY[self::key($path)] ?? (str_contains($path, 'ceiling') ? 'No limit' : 'Not set')),
            'number' => is_numeric($value) ? self::number((float) $value) : (self::EMPTY[self::key($path)] ?? 'Not set'),
            'months' => self::monthList((array) $value),
            'periods' => collect((array) $value)->map(fn ($p) => self::short((int) ($p[0] ?? 0)).'–'.self::short((int) ($p[1] ?? 0)))->implode(', ') ?: 'None',
            'slabs' => self::slabText($code, $path, (array) $value, $payload),
            'choice' => (string) ($spec['options'][$value] ?? $value),
            'bool' => $value ? 'Yes' : 'No',
            'classes' => collect((array) $value)->map(fn ($c) => (string) config("humiq.payroll.classifications.{$c}", $c))->implode(', ') ?: 'None',
            'tags' => implode(', ', array_map('strval', (array) $value)) ?: 'None',
            default => is_array($value) ? (string) json_encode($value, JSON_UNESCAPED_UNICODE) : (string) ($value ?? '—'),
        };
    }

    /**
     * What changed between two payloads, parameter by parameter.
     *
     * @return list<array{label: string, before: ?string, after: ?string}>
     */
    public static function diff(string $code, array $before, array $after): array
    {
        $old = collect(self::rows($code, $before))->keyBy('path');
        $new = collect(self::rows($code, $after))->keyBy('path');
        $out = [];
        foreach ($new->keys()->merge($old->keys())->unique() as $path) {
            $b = $old[$path]['text'] ?? null;
            $a = $new[$path]['text'] ?? null;
            if (! self::same(data_get($before, $path), data_get($after, $path))) {
                $out[] = ['label' => $new[$path]['label'] ?? $old[$path]['label'], 'before' => $b, 'after' => $a];
            }
        }

        return $out;
    }

    /**
     * What is wrong with a payload before it is published (an empty list when it is sound).
     *
     * @return list<string>
     */
    public static function problems(string $code, array $payload, string $prefix = '', ?array $root = null): array
    {
        $root ??= $payload;
        $problems = [];
        foreach ($payload as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $spec = self::spec($code, $path, $value);
            $label = $spec['label'];
            switch ($spec['kind']) {
                case 'group':
                case 'month_groups':
                    if (is_array($value)) {
                        $problems = [...$problems, ...self::problems($code, $value, $path, $root)];
                    }
                    break;
                case 'rate':
                    if ($value !== null && (! is_numeric($value) || $value < 0 || $value > 1)) {
                        $problems[] = "{$label}: give a percentage from 0 to 100.";
                    }
                    break;
                case 'money':
                case 'number':
                    if ($value !== null && (! is_numeric($value) || $value < 0)) {
                        $problems[] = "{$label}: give an amount of 0 or more.";
                    }
                    break;
                case 'months':
                    $months = (array) $value;
                    if ($months === [] || array_diff($months, array_keys(self::MONTHS)) !== []) {
                        $problems[] = "{$label}: choose at least one month.";
                    }
                    break;
                case 'periods':
                    foreach ((array) $value as $period) {
                        if (! isset(self::MONTHS[(int) ($period[0] ?? 0)], self::MONTHS[(int) ($period[1] ?? 0)])) {
                            $problems[] = "{$label}: each period needs a first and a last month.";
                            break;
                        }
                    }
                    break;
                case 'slabs':
                    $problems = [...$problems, ...self::slabProblems($code, $path, (array) $value, $root, $label)];
                    break;
                case 'choice':
                    if ($spec['options'] !== [] && ! array_key_exists((string) $value, $spec['options'])) {
                        $problems[] = "{$label}: choose one of the options.";
                    }
                    break;
                case 'classes':
                    if ((array) $value === []) {
                        $problems[] = "{$label}: choose at least one pay classification.";
                    }
                    break;
            }
        }

        return $problems;
    }

    /** Whether two payloads (or values) say the same thing (25000 and 25000.0 alike; key order ignored). */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    public static function percent(float $fraction): string
    {
        return rtrim(rtrim(number_format($fraction * 100, 4, '.', ''), '0'), '.').'%';
    }

    /** Rupees in Indian grouping: "₹25,000", "₹20,00,000", "₹0.75". */
    public static function inr(float $amount): string
    {
        $formatter = new \NumberFormatter('en_IN', \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, floor($amount) == $amount ? 0 : 2);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, floor($amount) == $amount ? 0 : 2);

        return '₹'.$formatter->format($amount);
    }

    private static function number(float $value): string
    {
        return floor($value) == $value ? IndianNumber::format($value) : rtrim(rtrim(IndianNumber::format($value, 4), '0'), '.');
    }

    private static function monthList(array $months): string
    {
        $months = array_map('intval', $months);
        sort($months);
        if ($months === range(1, 12)) {
            return 'Every month';
        }

        return collect($months)->map(fn (int $m) => self::MONTHS[$m] ?? (string) $m)->join(', ', ' and ') ?: 'None';
    }

    private static function short(int $month): string
    {
        return substr(self::MONTHS[$month] ?? '?', 0, 3);
    }

    private static function slabText(string $code, string $path, array $rows, array $payload): string
    {
        $width = max(array_map(fn ($r) => count((array) $r), $rows ?: [[0, 0]]));
        $columns = self::columns($code, $path, $payload, $width);
        $parts = [];
        foreach ($rows as $row) {
            $row = array_values((array) $row);
            $upper = $row[0] ?? null;
            $head = $upper === null ? 'above' : 'up to '.self::money((float) $upper);
            $rest = [];
            foreach (array_slice($row, 1) as $i => $cell) {
                [$label, $kind] = $columns[$i + 1] ?? ['', 'number'];
                $text = match ($kind) {
                    'rate' => is_numeric($cell) ? self::percent((float) $cell) : '—',
                    'money' => is_numeric($cell) ? self::money((float) $cell) : '—',
                    default => is_numeric($cell) ? self::number((float) $cell) : (string) $cell,
                };
                $rest[] = $width > 2 ? trim(preg_replace('/\s*\(.*\)$/', '', $label)).' '.$text : $text;
            }
            $parts[] = $head.': '.implode(', ', $rest);
        }

        return implode(' · ', $parts) ?: 'None';
    }

    /** @return list<string> */
    private static function slabProblems(string $code, string $path, array $rows, array $root, string $label): array
    {
        if ($rows === []) {
            return ["{$label}: add at least one row."];
        }
        $problems = [];
        $last = null;
        $columns = self::columns($code, $path, $root, max(array_map(fn ($r) => count((array) $r), $rows)));
        foreach (array_values($rows) as $i => $row) {
            $row = array_values((array) $row);
            $upper = $row[0] ?? null;
            if ($upper === null && $i !== count($rows) - 1) {
                $problems[] = "{$label}: only the last row can leave “up to” blank (and above).";
            }
            if ($upper !== null && (! is_numeric($upper) || ($last !== null && (float) $upper <= $last))) {
                $problems[] = "{$label}: the “up to” amounts must rise from row to row.";
            }
            $last = is_numeric($upper) ? (float) $upper : $last;
            foreach (array_slice($row, 1) as $j => $cell) {
                $kind = $columns[$j + 1][1] ?? 'number';
                if ($cell === null || ! is_numeric($cell) || $cell < 0 || ($kind === 'rate' && $cell > 1)) {
                    $problems[] = "{$label}: row ".($i + 1).' needs '.($kind === 'rate' ? 'a percentage from 0 to 100' : 'an amount of 0 or more').' in every column.';
                    break;
                }
            }
        }

        return array_values(array_unique($problems));
    }

    private static function key(string $path): string
    {
        return str_contains($path, '.') ? substr($path, strrpos($path, '.') + 1) : $path;
    }

    private static function guess(mixed $value): string
    {
        return match (true) {
            is_bool($value) => 'bool',
            is_array($value) && ($value === [] || array_is_list($value)) && is_array($value[0] ?? null) => 'slabs',
            is_array($value) && array_is_list($value) => 'tags',
            is_array($value) => 'group',
            is_float($value) && $value > 0 && $value < 1 => 'rate',
            is_numeric($value) => 'number',
            default => 'text',
        };
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(self::canonical(...), $value);
        }
        if (is_int($value) || is_float($value)) {
            return round((float) $value, 9);
        }

        return $value;
    }
}
