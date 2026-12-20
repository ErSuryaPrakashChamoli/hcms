<?php

namespace App\Domain\Payroll\Support;

use App\Domain\Platform\Services\SettingsRepository;

/**
 * Owner, 2026-12-11: every salary component is a whole rupee — 0 or more, never a fraction, never negative — on the
 * structure breakup (builder, salary wizard, salary card, uploads) and in the payroll run (each payslip line, after
 * proration). The balancing component (special allowance) takes up what rounding leaves, so a breakup still adds up
 * to the monthly CTC within a rupee. The gratuity provision is a whole rupee too; employer PF and ESI already are.
 *
 * Setting payroll.whole_amounts (Setup → Payroll → Payroll run), on by default. Off: amounts to the paisa, as before.
 */
final class WholeRupees
{
    public const SETTING = 'payroll.whole_amounts';

    public static function on(): bool
    {
        return (bool) app(SettingsRepository::class)->get(self::SETTING);
    }

    /** A component amount: never below 0, and a whole rupee (half up) when on() — otherwise to the paisa. */
    public static function component(float $amount): float
    {
        $amount = max(0.0, round($amount, 2));

        return self::on() ? round($amount) : $amount;
    }

    /**
     * Owner, 2026-12-20 ("nothing over" the CTC): what the CTC holds each month of a cost paid once or twice a year — a
     * twelfth of the year's amount rounded up to a whole rupee (to the paisa when not on()), so twelve months cover it.
     */
    public static function setAside(float $year): float
    {
        return self::on() ? ceil(round($year / 12, 4)) : ceil(round($year / 12 * 100, 4)) / 100;
    }

    /**
     * A payslip line (earning, deduction, reimbursement or employer contribution): a whole rupee, never below 0, when
     * on(); otherwise to the paisa, as before.
     */
    public static function line(float $amount): float
    {
        return self::on() ? max(0.0, round(round($amount, 2))) : round($amount, 2);
    }
}
