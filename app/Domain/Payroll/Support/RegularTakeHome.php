<?php

namespace App\Domain\Payroll\Support;

use Illuminate\Support\Carbon;

/**
 * Owner, 2026-12-02: the one meaning of "take-home" wherever HumIQ estimates it (salary breakups, comparisons, raises set
 * on net pay, salary uploads). It is the estimated regular monthly take-home: gross pay less the deductions made in every
 * month, before income tax (TDS). A deduction made only in some months (labour welfare fund, professional tax collected
 * half-yearly) is not in it: it is listed beside it with its months (`SalaryProposalPreview` `some_months`), and payroll
 * deducts it in those months. A deduction made every month at a different amount in one of them (Maharashtra's professional
 * tax in February) counts at its ordinary amount, and that month is listed too. The figure is therefore the same whichever
 * month it is worked out for, and a raise on net pay is worked out on it. It is never what a person receives in a given
 * month: only a payslip says that.
 */
final class RegularTakeHome
{
    public const LABEL = 'Estimated regular monthly take-home';

    /** In the middle of a sentence. */
    public const WORDS = 'estimated regular monthly take-home';

    public const MEANING = 'Gross pay less the deductions made every month, before income tax (TDS). It is an estimate: pay is different in a month with another deduction, income tax, loss of pay or a one-off payment.';

    public const SOME_MONTHS = 'Deducted only in some months (not in the take-home above)';

    /** "Jun, Dec". @param  iterable<int>  $months */
    public static function months(iterable $months): string
    {
        return collect($months)->map(fn ($m) => (int) $m)->unique()->sort()->map(fn (int $m) => Carbon::create(2000, $m, 1)->format('M'))->implode(', ');
    }

    /**
     * One some-months deduction in words: "Labour welfare fund, employee: 50.00 in Dec" or "Professional tax: 300.00 in
     * Feb (200.00 in the other months)".
     *
     * @param  array{label: string, months: list<int>, amount: ?float, instead_of: ?float}  $row
     */
    public static function sentence(array $row): string
    {
        return $row['label'].': '.($row['amount'] !== null ? number_format($row['amount'], 2).' in ' : 'in ').self::months($row['months'])
            .($row['instead_of'] !== null ? ' ('.number_format($row['instead_of'], 2).' in the other months)' : '');
    }
}
