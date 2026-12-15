<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Closure (K14 / D48 revised): each audit event keeps the organisation it belonged to when it was written (company,
 * department, location), sealed into its hash. Existing events are not touched: org_recorded stays null on them and
 * their hashes are made exactly as before. No foreign keys: the audit trail outlives the units it names.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->boolean('org_recorded')->nullable()->after('operation_id');
            $table->unsignedBigInteger('org_company_id')->nullable()->after('org_recorded');
            $table->unsignedBigInteger('org_department_id')->nullable()->after('org_company_id');
            $table->unsignedBigInteger('org_location_id')->nullable()->after('org_department_id');
            $table->index(['tenant_id', 'org_department_id'], 'audit_events_org_department_index');
            $table->index(['tenant_id', 'org_company_id'], 'audit_events_org_company_index');
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropIndex('audit_events_org_department_index');
            $table->dropIndex('audit_events_org_company_index');
            $table->dropColumn(['org_recorded', 'org_company_id', 'org_department_id', 'org_location_id']);
        });
    }
};
