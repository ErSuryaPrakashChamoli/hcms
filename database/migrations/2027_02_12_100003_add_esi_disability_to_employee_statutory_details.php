<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-11-29 statutory audit (AUD-02, owner-approved R1): ESI treats a person with disability differently — coverage up to
 * ₹25,000 of wages instead of ₹21,000 (S.O. 6339(E)) and, for up to three years, no employer share (SS (Central) Rules
 * r.19(2)–(3), borne by the Central Government). The employee's category under the Rights of Persons with Disabilities
 * Act, 2016 or the National Trust Act, 1999, from when, and from when ESIC's employer relief runs. Null = not recorded:
 * the general ceiling and the employer share apply, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('employee_statutory_details', 'disability_category')) {
            return;
        }
        Schema::table('employee_statutory_details', function (Blueprint $table) {
            $table->string('disability_category', 24)->nullable()->after('lwf_applicable');
            $table->date('disability_from')->nullable()->after('disability_category');
            $table->date('esi_relief_from')->nullable()->after('disability_from');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('employee_statutory_details', 'disability_category')) {
            Schema::table('employee_statutory_details', fn (Blueprint $table) => $table->dropColumn(['disability_category', 'disability_from', 'esi_relief_from']));
        }
    }
};
