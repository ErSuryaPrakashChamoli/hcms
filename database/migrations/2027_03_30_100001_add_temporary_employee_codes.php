<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Temporary IDs of joiners a recruitment system hands over (owner, 2026-12-28): each organisation sets their series per
 * company, beside its employee code series (employee_code_series.purpose), and an employee's record says whether the code
 * it carries is one (employees.code_is_temporary) until HR marks them as joined.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_code_series', function (Blueprint $table) {
            $table->string('purpose', 16)->default('employee')->after('employment_type_id');
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->boolean('code_is_temporary')->default(false)->after('employee_code');
        });
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('code_is_temporary'));
        Schema::table('employee_code_series', fn (Blueprint $table) => $table->dropColumn('purpose'));
    }
};
