<?php

namespace App\Domain\Website\Support;

use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Support\RuleParameters;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\Payroll\Support\CodeWages;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

/**
 * Statutory figures the public website's CTC calculator uses (resources/js/site.js reads them from the block's
 * data-rules and data-states attributes, so the labels, the note and the maths share one source). They mirror the India
 * compliance pack — database/data/compliance/in.php EPF v2, ESI v1, GRATUITY and each state's PT and LWF rule version —
 * and the evidence filed with it:
 *
 * - PF: 12% employee and 12% employer on PF wages, EPF Scheme, 2026 para 18(2) — owner, 2026-11-28: wages under the
 *   Labour Codes (the greater of basic + DA and half of gross; EPFO wage-ceiling FAQ Q25), as payroll takes them.
 *   Wage ceiling ₹25,000 a month from 17 Sep 2026 (S.O. 5109(E), replacing ₹15,000). An employee whose PF wages are
 *   above the ceiling when they would join is an "excluded employee" (EPF Scheme, 2026 para 2(f)(i)) and need not
 *   join; anyone at or below it must (EPFO wage-ceiling FAQs Q26–Q29). Contributions round to the nearest rupee.
 * - ESI (owner, 2026-11-28): 0.75% employee and 3.25% employer on WAGES as the Labour Codes define them — basic + DA +
 *   retaining allowance, plus the allowances above half of all pay, i.e. the greater of basic + DA and half of gross
 *   (SS Code s.2(88); SS (Central) Rules 2026 r.19; ESIC HQ letter of 11 Dec 2025) — not on gross. Coverage up to
 *   ₹21,000 a month of those wages (₹25,000 for a person with a disability; S.O. 6339(E), in force 21 Nov 2026); no
 *   employee share at a daily average wage of ₹176 or less (S.O. 6338(E)). Contributions round up to the next rupee.
 * - Gratuity: 15/26 of a month's wages under the Codes for each year, i.e. 4.81% a month of those wages (MoLE FAQs,
 *   25 Oct 2026), inside CTC or over and above it as the employer chooses.
 * - Professional tax and LWF (owner, 2026-11-28: "don't deduct PT or LWF without the state"): by the state chosen, from
 *   that state's rule version in force (StateLevies says whether it levies them at all).
 *
 * A website illustration, not payroll: payroll reads the rule versions per employee and month.
 *
 * Owner, 2026-11-29 ("what if the law changes"): the PF, ESI, gratuity and Labour Code wage figures come from the rule
 * versions in force today (EPF, ESI, GRATUITY, CODE_WAGES) like PT and LWF already did, so a law change published on
 * Compliance rules reaches the calculator too. The constants below are only the fallback before the packs are loaded.
 * Cached for an hour a day; publishing, verifying or rejecting a version and changing a state's levies clear it.
 */
final class CalculatorRules
{
    public const PF_RATE = 0.12;

    public const PF_WAGE_CEILING = 25000;

    public const PF_CEILING_FROM = '17 September 2026';

    public const ESI_EMPLOYEE_RATE = 0.0075;

    public const ESI_EMPLOYER_RATE = 0.0325;

    public const ESI_WAGE_CEILING = 21000;

    public const ESI_WAGE_CEILING_DISABILITY = 25000;

    public const ESI_EXEMPT_DAILY_WAGE = 176;

    /** 15/26 of a month's wages a year, a twelfth a month (≈ 4.81%). */
    public const GRATUITY_SHARE = 0.0481;

    /** The Labour Codes' wages: the other remuneration above this share of all pay is added back to basic + DA. */
    public const CODE_WAGE_SHARE = 0.5;

    /** PT rule parameters the calculator reads (StatutoryEngine::professionalTax). */
    private const PT_KEYS = ['basis', 'slabs', 'deduction_months', 'month_slabs', 'february_amount', 'march_amount', 'female_exempt_upto', 'min_annual_salary'];

    /** LWF rule parameters the calculator reads (StatutoryEngine::labourWelfareFund). */
    private const LWF_KEYS = ['months', 'employee_amount', 'employer_amount', 'employee_rate', 'employee_cap', 'employer_multiplier', 'wage_ceiling', 'wage_floor', 'slabs'];

    /** @return array<string, float|int|string> what the CTC calculator's script needs, from the rule versions in force today */
    public static function ctc(): array
    {
        $fallback = [
            'pf_rate' => self::PF_RATE, 'pf_employer_rate' => self::PF_RATE, 'pf_ceiling' => self::PF_WAGE_CEILING,
            'pf_admin_rate' => self::FALLBACK['EPF']['admin_rate'], 'edli_rate' => self::FALLBACK['EPF']['edli_rate'], 'edli_ceiling' => self::FALLBACK['EPF']['edli_wage_ceiling'],
            'esi_employee' => self::ESI_EMPLOYEE_RATE, 'esi_employer' => self::ESI_EMPLOYER_RATE,
            'esi_ceiling' => self::ESI_WAGE_CEILING, 'esi_ceiling_disability' => self::ESI_WAGE_CEILING_DISABILITY,
            'esi_exempt_daily' => self::ESI_EXEMPT_DAILY_WAGE, 'gratuity' => self::GRATUITY_SHARE, 'code_share' => self::CODE_WAGE_SHARE,
            'pf_from' => self::PF_CEILING_FROM, 'pf_round' => 'nearest', 'esi_round' => 'ceil', 'esi_daily_divisor' => 26,
        ];
        try {
            return Cache::remember(self::key('ctc'), 3600, function () use ($fallback): array {
                $rules = app(ComplianceRules::class);
                $on = today();
                $epf = $rules->resolve('EPF', $on);
                $esi = $rules->resolve('ESI', $on);
                $gratuity = $rules->resolve('GRATUITY', $on);
                $code = CodeWages::definition($on);
                $pick = fn ($rule, string $key, string $default) => is_numeric($rule?->param($key)) ? $rule->param($key) + 0 : $fallback[$default];

                return [
                    'pf_rate' => $pick($epf, 'employee_rate', 'pf_rate'), 'pf_employer_rate' => $pick($epf, 'employer_rate', 'pf_employer_rate'),
                    'pf_ceiling' => $pick($epf, 'wage_ceiling', 'pf_ceiling'),
                    'pf_admin_rate' => $pick($epf, 'admin_rate', 'pf_admin_rate'), 'edli_rate' => $pick($epf, 'edli_rate', 'edli_rate'), 'edli_ceiling' => $pick($epf, 'edli_wage_ceiling', 'edli_ceiling'),
                    'esi_employee' => $pick($esi, 'employee_rate', 'esi_employee'), 'esi_employer' => $pick($esi, 'employer_rate', 'esi_employer'),
                    'esi_ceiling' => $pick($esi, 'wage_ceiling', 'esi_ceiling'),
                    // Not (yet) parameters of the ESI rule: read when a later version adds them.
                    'esi_ceiling_disability' => $pick($esi, 'disability_wage_ceiling', 'esi_ceiling_disability'),
                    'esi_exempt_daily' => $pick($esi, 'employee_exempt_daily_average_wage', 'esi_exempt_daily'),
                    // The daily wage is the month's rate ÷ this (SS (Central) Rules r.2(1)(h)), as payroll works it out.
                    'esi_daily_divisor' => $pick($esi, 'daily_wage_divisor', 'esi_daily_divisor'),
                    'gratuity' => $pick($gratuity, 'rate', 'gratuity'),
                    'code_share' => $code['share'] ?? $fallback['code_share'],
                    // The date the PF version in force (and its wage ceiling) took effect.
                    'pf_from' => $epf?->effective_from?->format('j F Y') ?? $fallback['pf_from'],
                    // Each scheme's rounding, as the engine applies it (StatutoryEngine::round).
                    'pf_round' => (string) ($epf?->param('round') ?? $fallback['pf_round']), 'esi_round' => (string) ($esi?->param('round') ?? $fallback['esi_round']),
                ];
            }) + $fallback;
        } catch (Throwable $e) {
            report($e);

            return $fallback;
        }
    }

    // ------------------------------------------------------------------ Income tax, PF and bonus calculators (2026-11-29)

    /**
     * Owner, 2026-11-29: income tax, PF and statutory bonus calculators "as per latest compliance", which the website's
     * administrators can change in the CMS. Each reads one rule's version in force today (Compliance rules), so a law
     * change published there reaches the page as it reaches payroll; a calculator block may instead carry figures set on
     * the page (forBlock()). Kind => rule code.
     */
    public const RULES = ['income_tax' => 'TDS', 'pf' => 'EPF', 'bonus' => 'BONUS'];

    /** A regime's parameters the income tax calculator reads (TaxComputer::monthlyTds, annualTax). */
    private const TAX_REGIME_KEYS = ['slabs', 'slabs_senior', 'slabs_super_senior', 'standard_deduction', 'rebate_income_limit', 'rebate_max', 'marginal_relief',
        'allow_chapter_via', 'limits', 'hra_exempt', 'house_property_interest_limit'];

    /** Parameters of each rule the calculators read; a value of a list names a group's own keys. */
    private const RULE_KEYS = [
        'TDS' => ['new' => self::TAX_REGIME_KEYS, 'old' => self::TAX_REGIME_KEYS, 'cess_rate', 'surcharge', 'surcharge_new_regime_cap', 'surcharge_marginal_relief'],
        'EPF' => ['employee_rate', 'employer_rate', 'eps_rate', 'wage_ceiling', 'eps_wage_ceiling', 'edli_rate', 'edli_wage_ceiling', 'admin_rate', 'round'],
        'BONUS' => ['eligibility_ceiling', 'calculation_ceiling', 'calculation_ceiling_rule', 'minimum_rate', 'minimum_amount', 'maximum_rate', 'minimum_days', 'payment_within_months'],
    ];

    /** Parameters the page editor leaves alone (how the rule works, not a figure). */
    private const NOT_EDITED = ['BONUS' => ['calculation_ceiling_rule']];

    /**
     * Fallbacks before the rule packs are loaded: TDS v5 (tax year 2026-27, Income-tax Act 2025), EPF v4 (₹25,000 ceiling
     * from 17 Sep 2026) and BONUS v2 (Code on Wages) of database/data/compliance/in.php.
     */
    private const FALLBACK = [
        'TDS' => [
            'new' => ['slabs' => [[400000, 0], [800000, 0.05], [1200000, 0.1], [1600000, 0.15], [2000000, 0.2], [2400000, 0.25], [null, 0.3]], 'standard_deduction' => 75000,
                'rebate_income_limit' => 1200000, 'rebate_max' => 60000, 'marginal_relief' => true, 'allow_chapter_via' => ['80CCD2'], 'limits' => ['80CCD2_rate' => 0.14]],
            'old' => ['slabs' => [[250000, 0], [500000, 0.05], [1000000, 0.2], [null, 0.3]], 'slabs_senior' => [[300000, 0], [500000, 0.05], [1000000, 0.2], [null, 0.3]],
                'slabs_super_senior' => [[500000, 0], [1000000, 0.2], [null, 0.3]], 'standard_deduction' => 50000, 'rebate_income_limit' => 500000, 'rebate_max' => 12500, 'marginal_relief' => false,
                'allow_chapter_via' => ['80C', '80CCD1B', '80D', '80E', '80G', '80TTA', '80CCD2'],
                'limits' => ['80C' => 150000, '80CCD1B' => 50000, '80D' => ['self_family' => 25000, 'self_family_senior' => 50000, 'parents' => 25000, 'parents_senior' => 50000, 'checkup' => 5000], '80TTA' => 10000, '80CCD2_rate' => 0.10],
                'hra_exempt' => true, 'house_property_interest_limit' => 200000],
            'cess_rate' => 0.04, 'surcharge' => [[5000000, 0], [10000000, 0.1], [20000000, 0.15], [50000000, 0.25], [null, 0.37]], 'surcharge_new_regime_cap' => 0.25, 'surcharge_marginal_relief' => true,
        ],
        'EPF' => ['employee_rate' => 0.12, 'employer_rate' => 0.12, 'eps_rate' => 0.0833, 'wage_ceiling' => 25000, 'eps_wage_ceiling' => 25000, 'edli_rate' => 0.005, 'edli_wage_ceiling' => 25000, 'admin_rate' => 0.005, 'round' => 'nearest'],
        'BONUS' => ['eligibility_ceiling' => 21000, 'calculation_ceiling' => 7000, 'calculation_ceiling_rule' => 'max_with_minimum_wage', 'minimum_rate' => 1 / 12, 'minimum_amount' => 100, 'maximum_rate' => 0.2, 'minimum_days' => 30, 'payment_within_months' => 8],
    ];

    /**
     * Interest on a self-occupied house's loan set off in the old regime, at most ₹2,00,000 a year (Income-tax Act, 2025
     * s.22(2), formerly s.24(b) of the 1961 Act), nothing in the new regime. Payroll reads it from the TDS rule only when a
     * version sets `house_property_interest_limit` (TaxComputer; TDS v5 does, from tax year 2026-27); for a version that
     * does not, the calculator uses this figure.
     */
    public const HOME_LOAN_INTEREST_LIMIT = 200000;

    /** Employer NPS deductible for a government employer's staff, either regime (Income-tax Act, 2025 s.124(1)(a)). */
    public const GOVERNMENT_NPS_RATE = 0.14;

    /** No pension (EPS) contribution once a member is 58: the whole employer share goes to the PF account (EPS 1995 para 6). */
    public const EPS_STOP_AGE = 58;

    /** The EPF interest rate a PF calculator block starts with (% a year) — declared each year by the EPFO. */
    public const PF_INTEREST_RATE = 8.25;

    /**
     * The figures a calculator reads, from its rule's version in force today: `params` (the rule's parameters the
     * calculator uses) and `rule` (which version, from when). Cached like ctc(); forget() clears it.
     *
     * @return array{params: array<string, mixed>, rule: array{code: string, name: ?string, version: ?int, from: ?string, verified: bool}, tax_year?: string, website_only?: list<string>}
     */
    public static function figures(string $kind): array
    {
        $code = self::RULES[$kind] ?? throw new InvalidArgumentException("No rule-backed calculator {$kind}.");
        $fallback = fn () => self::shape($kind, ['params' => self::FALLBACK[$code], 'rule' => ['code' => $code, 'name' => null, 'version' => null, 'from' => null, 'verified' => false]]);
        try {
            return Cache::remember(self::key($kind), 3600, function () use ($code, $kind, $fallback): array {
                $rule = app(ComplianceRules::class)->resolve($code, today());
                if ($rule === null) {
                    return $fallback();
                }

                return self::shape($kind, [
                    'params' => self::pick((array) $rule->parameters, self::RULE_KEYS[$code]),
                    'tax_year' => is_string($rule->param('legal_basis.tax_year')) ? $rule->param('legal_basis.tax_year') : null,
                    'rule' => ['code' => $code, 'name' => (string) $rule->name, 'version' => (int) $rule->version, 'from' => $rule->effective_from?->format('j F Y'),
                        'verified' => $rule->verification_status === ComplianceRule::VERIFIED],
                ]);
            });
        } catch (Throwable $e) {
            report($e);

            return $fallback();
        }
    }

    /**
     * The figures a calculator block shows: the rule's (figures()), or — when the block says "set on this page" — the
     * block's own figures laid over them (a figure the page leaves out stays the rule's).
     *
     * @param  array<string, mixed>  $data  the block's data
     * @return array{params: array<string, mixed>, rule: array<string, mixed>, source: string}
     */
    public static function forBlock(string $kind, array $data): array
    {
        $figures = self::figures($kind);
        $figures['source'] = 'rules';
        if (($data['figures'] ?? 'rules') === 'page' && is_array($data['custom'] ?? null) && $data['custom'] !== []) {
            $code = self::RULES[$kind];
            $figures['params'] = self::sanitise(self::overlay($figures['params'], self::pick($data['custom'], self::RULE_KEYS[$code])));
            $figures['source'] = 'page';
        }

        return $figures;
    }

    /** The parameters a page editor offers for a calculator (the rule's, without the ones that say how it works). */
    public static function editable(string $kind): array
    {
        $code = self::RULES[$kind];

        return array_diff_key(self::figures($kind)['params'], array_flip(self::NOT_EDITED[$code] ?? []));
    }

    /** @return array<string, mixed> the figures with what the calculator needs that the rule does not hold */
    private static function shape(string $kind, array $figures): array
    {
        if ($kind === 'income_tax') {
            // The old regime sets off home-loan interest up to the Act's limit; the new regime does not (s.22(2) proviso).
            if (! isset($figures['params']['old']['house_property_interest_limit'])) {
                $figures['params']['old']['house_property_interest_limit'] = self::HOME_LOAN_INTEREST_LIMIT;
                $figures['website_only'][] = 'old.house_property_interest_limit';
            }
            // Employer NPS for a Central or State Government employer: 14% in both regimes (s.124(1)(a)); the rule's
            // regime rates are a private employer's (10% old, 14% new).
            $figures['params']['government_nps_rate'] ??= self::GOVERNMENT_NPS_RATE;
            $figures['website_only'][] = 'government_nps_rate';
            // The tax year the version states (legal_basis), else the one today falls in (April to March).
            $start = today()->month >= 4 ? today()->year : today()->year - 1;
            $figures['tax_year'] = $figures['tax_year'] ?? $start.'-'.substr((string) ($start + 1), 2);
        } else {
            unset($figures['tax_year']);
        }
        $figures['params'] = self::sanitise($figures['params']);

        return $figures;
    }

    /**
     * Only the listed keys of a payload (a list value names a group's keys).
     *
     * @param  array<int|string, string|list<string>>  $keys
     */
    private static function pick(array $payload, array $keys): array
    {
        $out = [];
        foreach ($keys as $key => $inner) {
            if (is_array($inner)) {
                if (is_array($payload[$key] ?? null)) {
                    $out[$key] = array_intersect_key($payload[$key], array_flip($inner));
                }
            } elseif (array_key_exists($inner, $payload)) {
                $out[$inner] = $payload[$inner];
            }
        }

        return $out;
    }

    /** $over laid on $base: groups merge key by key, anything else (numbers, slab tables) is replaced whole. */
    private static function overlay(array $base, array $over): array
    {
        foreach ($over as $key => $value) {
            // A blank figure on the page means what it means on Compliance rules (no limit), so null replaces too.
            $base[$key] = is_array($value) && ! array_is_list($value) && is_array($base[$key] ?? null) && ! array_is_list($base[$key])
                ? self::overlay($base[$key], $value)
                : $value;
        }

        return $base;
    }

    /** Slab tables in order (lowest band first, "and above" last) with numeric cells; anything unusable left out. */
    private static function sanitise(array $params): array
    {
        foreach ($params as $key => $value) {
            if (is_array($value) && ! array_is_list($value)) {
                $params[$key] = self::sanitise($value);
            } elseif (is_array($value) && in_array($key, ['slabs', 'slabs_senior', 'slabs_super_senior', 'surcharge'], true)) {
                $rows = array_values(array_filter(array_map(fn ($row) => is_array($row) && is_numeric(array_values($row)[1] ?? null)
                    ? [is_numeric(array_values($row)[0] ?? null) ? (float) array_values($row)[0] + 0 : null, (float) array_values($row)[1] + 0] : null, $value)));
                usort($rows, fn ($a, $b) => [$a[0] === null, $a[0]] <=> [$b[0] === null, $b[0]]);
                $params[$key] = $rows;
            }
        }

        return $params;
    }

    /** One figure of ctc() ("pf_ceiling", "esi_ceiling", …). */
    public static function value(string $key): float|int|string
    {
        return self::ctc()[$key];
    }

    /** The rule versions changed (published, verified, rejected, or a state's levies): read them again. */
    public static function forget(): void
    {
        Cache::forget(self::key('ctc'));
        Cache::forget(self::key('states'));
        foreach (array_keys(self::RULES) as $kind) {
            Cache::forget(self::key($kind));
        }
    }

    private static function key(string $part): string
    {
        return "website.calculator.{$part}.".today()->toDateString();
    }

    /**
     * Every state and union territory for the calculator: its name, and its professional tax and labour welfare fund —
     * false where the state has none, null where it has one but HumIQ holds no rule version for it yet, else the
     * parameters of the version in force today.
     *
     * @return array<string, array{name: string, pt: array<string, mixed>|false|null, lwf: array<string, mixed>|false|null}>
     */
    public static function states(): array
    {
        return Cache::remember(self::key('states'), 3600, function (): array {
            $levies = app(StateLevies::class);
            $rules = app(ComplianceRules::class);
            $on = today();
            $out = [];
            foreach ((array) config('humiq.compliance.states') as $code => $name) {
                $out[$code] = ['name' => (string) $name, 'pt' => self::levy($levies->pt($code, $on), fn () => $rules->resolve('PT', $on, $code), self::PT_KEYS),
                    'lwf' => self::levy($levies->lwf($code, $on), fn () => $rules->resolve('LWF', $on, $code), self::LWF_KEYS)];
            }

            return $out;
        });
    }

    /** @return array<string, mixed>|false|null */
    private static function levy(?bool $levied, callable $rule, array $keys): array|false|null
    {
        if ($levied === false) {
            return false;
        }
        try {
            $version = $rule();
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return $version === null ? null : array_intersect_key((array) $version->parameters, array_flip($keys));
    }

    /** "4.81%", "12%", "0.75%" */
    public static function percent(float $fraction): string
    {
        return rtrim(rtrim(number_format($fraction * 100, 2, '.', ''), '0'), '.').'%';
    }

    /** "₹25,000", "₹1,50,000" — Indian digit grouping, as RuleParameters shows amounts. */
    public static function inr(int $amount): string
    {
        return RuleParameters::inr($amount);
    }
}
