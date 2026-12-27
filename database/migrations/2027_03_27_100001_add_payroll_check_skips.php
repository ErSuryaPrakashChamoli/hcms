<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-27: a pre-payroll check can be skipped as well as checked (payroll_prerun_checks.resolution, with the
 * rows it covered, so it lapses only when somebody new appears), and a run keeps the people it left out because payroll
 * could not pay them (payroll_runs.left_out).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payroll_prerun_checks', 'resolution')) {
            Schema::table('payroll_prerun_checks', function (Blueprint $table) {
                $table->string('resolution', 16)->default('checked')->after('check_key');
                $table->json('seen_rows')->nullable()->after('seen_signature');
            });
        }
        if (! Schema::hasColumn('payroll_runs', 'left_out')) {
            Schema::table('payroll_runs', function (Blueprint $table) {
                $table->json('left_out')->nullable()->after('exception_count');
            });
        }
    }

    public function down(): void
    {
        Schema::table('payroll_prerun_checks', fn (Blueprint $table) => $table->dropColumn(['resolution', 'seen_rows']));
        Schema::table('payroll_runs', fn (Blueprint $table) => $table->dropColumn('left_out'));
    }
};
