<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HCM programme K (2026-12-14): an SLA policy may name escalation levels (first response and / or resolution overdue,
 * each with its own recipients), the same ladder grievance categories use. Blank keeps the role / repeat / maximum
 * escalation as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('service_sla_policies', 'escalation_levels')) {
            Schema::table('service_sla_policies', function (Blueprint $table) {
                $table->json('escalation_levels')->nullable()->after('max_escalation_level');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('service_sla_policies', 'escalation_levels')) {
            Schema::table('service_sla_policies', function (Blueprint $table) {
                $table->dropColumn('escalation_levels');
            });
        }
    }
};
