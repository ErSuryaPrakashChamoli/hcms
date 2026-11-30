<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-11-28: LWF on each employee (null = applies wherever the employee's state has a labour welfare fund, as
 * PF and PT default), and the company's choice whether the gratuity provision is part of CTC or over and above it
 * (false = over and above: the salary breakups existing salaries were set on stay as they are).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employee_statutory_details', 'lwf_applicable')) {
            Schema::table('employee_statutory_details', function (Blueprint $table) {
                $table->boolean('lwf_applicable')->nullable()->after('pt_applicable');
            });
        }
        if (! Schema::hasColumn('company_statutory_profiles', 'gratuity_in_ctc')) {
            Schema::table('company_statutory_profiles', function (Blueprint $table) {
                $table->boolean('gratuity_in_ctc')->default(false)->after('pf_restrict_to_ceiling');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employee_statutory_details', 'lwf_applicable')) {
            Schema::table('employee_statutory_details', fn (Blueprint $table) => $table->dropColumn('lwf_applicable'));
        }
        if (Schema::hasColumn('company_statutory_profiles', 'gratuity_in_ctc')) {
            Schema::table('company_statutory_profiles', fn (Blueprint $table) => $table->dropColumn('gratuity_in_ctc'));
        }
    }
};
