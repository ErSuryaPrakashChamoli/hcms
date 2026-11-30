<?php

namespace App\Domain\Payroll\Support;

use App\Domain\Compliance\Services\ComplianceRules;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * "Wages" under the Labour Codes (Code on Social Security, 2020 s.2(88); Code on Wages, 2019 s.2(y)), in force from
 * 21 November 2025: basic pay, dearness allowance and retaining allowance, plus — where the other remuneration is more
 * than half of all remuneration — the part above that half. Worked out, that is the greater of the core and half of the
 * total:
 *
 *   wages = core + max(0, (total − core) − 50% × total) = max(core, 50% × total)
 *
 * The core is the earnings classified basic, DA or retaining allowance; the total is the remuneration the caller counts
 * (for ESI, the earnings marked as ESI wages; for PF, gross pay, with the earnings marked PF applicable counted in full).
 * Owner, 2026-11-28: ESI coverage (₹21,000) and contributions, PF wages and the gratuity provision read it.
 *
 * Owner, 2026-11-29 ("what if the law changes"): the definition is a dated statutory rule, CODE_WAGES (core
 * classifications, share), changed on Compliance → Compliance rules → Law change like any other. Before the rule
 * packs are loaded the release default applies (peopleos.payroll.code_wages); once they are, a date without a version
 * in force (before 21 Nov 2025) means each Act's own wage heads.
 */
final class CodeWages
{
    public const RULE = 'CODE_WAGES';

    /**
     * The definition in force on the date: its core classifications, the share and the rule version (null when it comes
     * from the release default); null when the Codes' definition does not govern the date.
     *
     * @return array{core: list<string>, share: float, rule: ?string}|null
     */
    public static function definition(CarbonInterface|string|null $on = null): ?array
    {
        $day = Carbon::parse($on ?? now())->toDateString();
        try {
            $rules = app(ComplianceRules::class);
            if ($rules->has(self::RULE)) {
                // Asked for every earning of every employee: worked out once per day and request.
                return $rules->remember(self::RULE.'|'.$day, function () use ($rules, $day): ?array {
                    $rule = $rules->resolve(self::RULE, $day);

                    return $rule === null ? null : [
                        'core' => array_values(array_map('strval', (array) $rule->param('core', ['basic', 'da', 'retaining']))),
                        'share' => (float) $rule->param('share', 0.5),
                        'rule' => $rule->label(),
                    ];
                });
            }
        } catch (Throwable) {
            // No database (e.g. building config): the release default below.
        }
        $from = config('peopleos.payroll.code_wages.from');
        if ($from === null || $day < (string) $from) {
            return null;
        }

        return [
            'core' => array_values((array) config('peopleos.payroll.code_wages.core', ['basic', 'da', 'retaining'])),
            'share' => (float) config('peopleos.payroll.code_wages.share', 50) / 100,
            'rule' => null,
        ];
    }

    /** @return list<string> the classifications that are wages in full (basic, DA, retaining allowance) */
    public static function core(CarbonInterface|string|null $on = null): array
    {
        return self::definition($on)['core'] ?? array_values((array) config('peopleos.payroll.code_wages.core', ['basic', 'da', 'retaining']));
    }

    /** Whether an earning of this classification is wages in full (the rest counts only through the add-back). */
    public static function isCore(?string $classification, CarbonInterface|string|null $on = null): bool
    {
        return in_array((string) $classification, self::core($on), true);
    }

    /** The share p of all remuneration the other remuneration may be before the rest is added back (0.5 = one-half). */
    public static function share(CarbonInterface|string|null $on = null): float
    {
        return self::definition($on)['share'] ?? (float) config('peopleos.payroll.code_wages.share', 50) / 100;
    }

    /** Whether the Codes' definition governs a date (from 21 Nov 2025; before it, each Act's own wage heads). */
    public static function inForce(CarbonInterface|string|null $on): bool
    {
        return self::definition($on) !== null;
    }

    /**
     * Wages from the core and the total remuneration. The other remuneration above the share p of the total is added back
     * (s.2(88) proviso: "exceeds one-half, or such other per cent. as may be notified"):
     *
     *   wages = core + max(0, (total − core) − p × total) = max(core, (1 − p) × total)
     *
     * At p = one-half that is the greater of the core and half the total. 2026-11-29 statutory audit: the earlier
     * max(core, p × total) was right only at one-half; with p now changeable on screen, the general form is used (no
     * figure changes while p is one-half).
     */
    public static function of(float $core, float $total, CarbonInterface|string|null $on = null): float
    {
        $core = max(0.0, $core);
        if ($total <= $core) {
            return round($core, 2);
        }

        return round(max($core, $total * (1 - self::share($on))), 2);
    }

    /**
     * The add-back on its own (what the other remuneration adds above the core), for showing the working.
     */
    public static function addBack(float $core, float $total, CarbonInterface|string|null $on = null): float
    {
        return round(self::of($core, $total, $on) - max(0.0, $core), 2);
    }
}
