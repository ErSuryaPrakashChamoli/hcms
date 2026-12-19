<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-19: consultants held in HumIQ who are not employees stay out of gratuity. Null = applies, as LWF, so
 * everyone already on file keeps gratuity.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employee_statutory_details', 'gratuity_applicable')) {
            Schema::table('employee_statutory_details', function (Blueprint $table) {
                $table->boolean('gratuity_applicable')->nullable()->after('lwf_applicable');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employee_statutory_details', 'gratuity_applicable')) {
            Schema::table('employee_statutory_details', fn (Blueprint $table) => $table->dropColumn('gratuity_applicable'));
        }
    }
};
