<?php

namespace App\Support\Money;

use Closure;

/**
 * How numbers read on screen (owner, 2026-12-30: "all the numbers in INR standard format, everywhere, but not in
 * downloads"): 11,30,386.00 — the last three digits, then groups of two. Rounds exactly as number_format() does.
 *
 * Two things keep the 1,130,386.00 grouping: an amount shown beside a currency other than the rupee, and whatever a
 * download is built from. A file that reuses the screen's sentences is built inside forDownload().
 */
final class IndianNumber
{
    /** The locale Filament's own number and money columns use. */
    public const LOCALE = 'en_IN';

    private static int $downloads = 0;

    public static function format(int|float|null $number, int $decimals = 0, ?string $currency = null): string
    {
        $number = (float) $number;
        if (self::$downloads > 0 || self::locale($currency) !== self::LOCALE) {
            return number_format($number, $decimals);
        }
        [$whole, $fraction] = array_pad(explode('.', number_format($number, $decimals, '.', ''), 2), 2, null);
        $whole = (string) preg_replace('/(?<=\d)(?=(?:\d{2})*\d{3}$)/', ',', $whole);

        return $fraction === null ? $whole : $whole.'.'.$fraction;
    }

    /** Lakhs and crores for rupees (and where no currency is named), the usual thousands for any other currency. */
    public static function locale(?string $currency = null): string
    {
        return blank($currency) || strtoupper((string) $currency) === 'INR' ? self::LOCALE : 'en';
    }

    /**
     * Builds a file with the grouping downloads have always had.
     *
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public static function forDownload(Closure $build): mixed
    {
        self::$downloads++;
        try {
            return $build();
        } finally {
            self::$downloads--;
        }
    }
}
