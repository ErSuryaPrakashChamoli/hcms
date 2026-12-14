<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The head of a department (an employee), so a workflow can send an approval to "the head of the employee's department"
 * (decision D50). Optional: a department without a head uses its parent department's head, then the node's fallback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('departments', 'head_employee_id')) {
            return;
        }
        Schema::table('departments', function (Blueprint $table) {
            $table->foreignId('head_employee_id')->nullable()->after('parent_department_id')->constrained('employees')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('departments', 'head_employee_id')) {
            return;
        }
        Schema::table('departments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('head_employee_id');
        });
    }
};
