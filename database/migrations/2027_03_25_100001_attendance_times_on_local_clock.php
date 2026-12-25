<?php

use App\Domain\Attendance\Services\AttendanceClockRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-22: attendance moves off the server's UTC clock (AttendanceTimezone). Regularisations keep the zone their
 * times were typed on, as punches do. Typed, uploaded and offset-less device punches and regularisation times kept as
 * "09:30 UTC" are read again on the employee's attendance clock, and open days are worked out again; days locked by
 * payroll or in a closed month stay as they were (AttendanceClockRepair). Safe to run again: what was read is marked.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('attendance_regularisations', 'source_timezone')) {
            Schema::table('attendance_regularisations', function (Blueprint $table) {
                $table->string('source_timezone', 64)->nullable()->after('requested_out');
            });
        }

        $progress = function (int $tenantId, int $done, int $total): void {
            echo "  Attendance clock, organisation {$tenantId}: {$done} of {$total} day(s) worked out again…".PHP_EOL;
        };
        foreach (app(AttendanceClockRepair::class)->run($progress) as $tenantId => $counts) {
            if ($counts['punches'] + $counts['regularisations'] + $counts['days'] > 0) {
                echo "  Attendance clock, organisation {$tenantId}: {$counts['punches']} punch(es) and {$counts['regularisations']} regularisation(s) read on the local clock, {$counts['days']} day(s) worked out again, {$counts['kept']} kept as they were.".PHP_EOL;
            }
        }
    }

    public function down(): void
    {
        // The times are not moved back: they are now the moments they are.
        if (Schema::hasColumn('attendance_regularisations', 'source_timezone')) {
            Schema::table('attendance_regularisations', function (Blueprint $table) {
                $table->dropColumn('source_timezone');
            });
        }
    }
};
