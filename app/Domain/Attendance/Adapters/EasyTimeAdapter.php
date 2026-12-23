<?php

namespace App\Domain\Attendance\Adapters;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * EasyTime Pro (ZKTeco) punches: rows of its `iclock_transaction` table, {"rows": [{"id", "emp_code", "punch_time",
 * "punch_state", "terminal_sn", "tz"?, ...}]}. EasyTimeSync reads them from the database; a sync agent may push the same
 * rows to the device API.
 *
 * - punch_time is the device's local time; `tz` is its offset in minutes (iclock_terminal.terminal_tz, 330 = +05:30;
 *   a value of 14 or less is read as hours). Without it the device's own timezone setting applies.
 * - punch_state 0/3/4 (check in, break in, overtime in) is in, 1/2/5 is out; 255 (no state key pressed) is auto.
 * - The row id with its time identifies the punch: the same row read again is a duplicate.
 */
final class EasyTimeAdapter implements BiometricAdapter
{
    public function normalise(array $payload): array
    {
        $punches = [];
        foreach ((array) ($payload['rows'] ?? []) as $row) {
            $row = (array) $row;
            $at = self::localTime($row['punch_time'] ?? null);
            $punches[] = [
                'employee_code' => trim((string) ($row['emp_code'] ?? '')),
                'punched_at' => $at ?? '',
                'timezone' => self::offset($row['tz'] ?? null),
                'direction' => match (trim((string) ($row['punch_state'] ?? ''))) {
                    '0', '3', '4' => 'in',
                    '1', '2', '5' => 'out',
                    default => 'auto',
                },
                'external_id' => self::externalId($row),
                'latitude' => is_numeric($row['latitude'] ?? null) && (float) $row['latitude'] != 0.0 ? (float) $row['latitude'] : null,
                'longitude' => is_numeric($row['longitude'] ?? null) && (float) $row['longitude'] != 0.0 ? (float) $row['longitude'] : null,
                'terminal_sn' => isset($row['terminal_sn']) ? trim((string) $row['terminal_sn']) : null,
                'terminal_alias' => isset($row['terminal_alias']) ? trim((string) $row['terminal_alias']) : null,
                'verify_type' => $row['verify_type'] ?? null,
            ];
        }

        return $punches;
    }

    /** A UTC offset ("+05:30") from minutes (or hours, for 14 or less); null when there is none. */
    public static function offset(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }
        $minutes = (int) $value;
        if (abs($minutes) <= 14) {
            $minutes *= 60;
        }
        if (abs($minutes) > 14 * 60) {
            return null;
        }

        return sprintf('%s%02d:%02d', $minutes < 0 ? '-' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60);
    }

    /** How a row is known in HumIQ (attendance_punches.external_id): its row id with its time, "368285@2026-12-22 08:30:32". */
    public static function externalId(array $row): ?string
    {
        $at = self::localTime($row['punch_time'] ?? null);

        return isset($row['id']) && $at !== null ? $row['id'].'@'.$at : null;
    }

    /** The punch time as written on the device, to the second ("2026-12-22 09:01:07"); null when it cannot be read. */
    public static function localTime(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $value, 'UTC')->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
}
