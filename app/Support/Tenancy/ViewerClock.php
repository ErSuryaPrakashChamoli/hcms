<?php

namespace App\Support\Tenancy;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The clock of the person looking at the screen: their own time zone (profile), else their organisation's, else the
 * server's. The server runs on UTC, so anything read against the person's own clock (a greeting, today's date, "uploaded
 * at 12:24") must go through here. Filament's date-time columns, entries and pickers use it too (FilamentTimezone, set in
 * AppServiceProvider); a time formatted by hand goes through at().
 */
final class ViewerClock
{
    /** @var array<string, true>|null */
    private static ?array $known = null;

    public static function zone(): string
    {
        $zone = (string) (auth()->user()?->getAttributes()['timezone'] ?? '');
        if ($zone === '') {
            $zone = (string) (app(TenantContext::class)->current()?->getAttributes()['timezone'] ?? '');
        }
        self::$known ??= array_fill_keys(timezone_identifiers_list(), true);

        return $zone !== '' && isset(self::$known[$zone]) ? $zone : (string) config('app.timezone');
    }

    public static function now(): Carbon
    {
        return now()->setTimezone(self::zone());
    }

    /** A stored moment on the viewer's clock, for display only (a copy: the value itself is not changed). */
    public static function at(?CarbonInterface $at): ?Carbon
    {
        return $at === null ? null : Carbon::instance($at)->setTimezone(self::zone());
    }

    /** Good morning until noon, good afternoon until 5 pm, good evening after. */
    public static function greeting(): string
    {
        $hour = (int) self::now()->format('G');

        return $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
    }
}
