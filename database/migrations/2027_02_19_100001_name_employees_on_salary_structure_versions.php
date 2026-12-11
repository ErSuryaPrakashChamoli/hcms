<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-10: a salary structure version can name particular employees besides (or instead of) the company and
 * position dimensions it covers. A named employee is covered whatever their department, unit or grade, and a structure
 * that names an employee comes before every structure that covers them only through their company or position
 * (StructureMatches). Null = names nobody, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_structure_versions', function (Blueprint $table) {
            $table->json('employee_ids')->nullable()->after('applicability');
        });
    }

    public function down(): void
    {
        Schema::table('salary_structure_versions', function (Blueprint $table) {
            $table->dropColumn('employee_ids');
        });
    }
};
