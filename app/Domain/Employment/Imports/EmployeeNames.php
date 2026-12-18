<?php

namespace App\Domain\Employment\Imports;

use App\Domain\Employment\Models\Employee;
use Illuminate\Support\Str;

/** The "Employee name" column of uploads keyed by employee code: read to catch a wrong code, never to find the employee. */
final class EmployeeNames
{
    /**
     * Whether a name in the file is the employee's: every word of the shorter of the two is in the other, ignoring case,
     * accents, dots and extra spaces ("Tajassus Asfia" matches "tajassus  asfia"; an initial does not match a name).
     */
    public static function matches(string $given, Employee $employee): bool
    {
        $words = fn (?string $name) => array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(Str::ascii((string) $name))) ?: []));
        $given = $words($given);
        foreach ([$employee->person?->full_name, $employee->person?->display_name] as $name) {
            $theirs = $words($name);
            if ($given === [] || $theirs === []) {
                continue;
            }
            [$shorter, $longer] = count($given) <= count($theirs) ? [$given, $theirs] : [$theirs, $given];
            if (array_diff($shorter, $longer) === []) {
                return true;
            }
        }

        return $given === [];
    }

    /** The error for a name that is not the code's employee. */
    public static function mismatch(string $given, Employee $employee): string
    {
        return "Employee name '{$given}' is not {$employee->employee_code} (".$employee->person?->full_name.'): check the code.';
    }
}
