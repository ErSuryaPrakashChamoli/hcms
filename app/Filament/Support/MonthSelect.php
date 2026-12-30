<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Filament\Forms\Components\Select;

/**
 * A month chosen from a list, never typed (owner, 2026-12-30). The value is "2026-12"; the list reads "Dec 2026".
 */
final class MonthSelect
{
    /**
     * @param  int  $back  months offered before this one
     * @param  int  $ahead  months offered after this one
     * @param  Closure|null  $keep  months already on the record, offered even when outside the list
     */
    public static function make(string $name, string $label, int $back, int $ahead, ?Closure $keep = null): Select
    {
        return Select::make($name)->label($label)->native(false)
            ->options(fn (Select $component) => self::options(today()->subMonthsNoOverflow($back), today()->addMonthsNoOverflow($ahead), (array) $component->evaluate($keep)));
    }

    /**
     * @param  array<int, string|null>  $keep
     * @return array<string, string> "2026-12" => "Dec 2026", in month order
     */
    public static function options(CarbonInterface $from, CarbonInterface $to, array $keep = []): array
    {
        $months = array_values(array_filter($keep, fn ($month) => is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1));
        $last = $to->format('Y-m');
        for ($at = CarbonImmutable::parse($from->format('Y-m').'-01'); $at->format('Y-m') <= $last; $at = $at->addMonth()) {
            $months[] = $at->format('Y-m');
        }
        sort($months);
        $months = array_unique($months);

        return array_combine($months, array_map(fn (string $month) => CarbonImmutable::parse($month.'-01')->format('M Y'), $months));
    }
}
