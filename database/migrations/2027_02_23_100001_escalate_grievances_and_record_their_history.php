<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HCM programme K (2026-12-14): grievance escalation and history.
 *
 * - grievance_categories: an optional first-response target (hours) and the escalation levels (who is told when a
 *   first response or the resolution is overdue). No levels = the daily overdue reminder to the handler, as before.
 * - grievances: the first-response clock and the escalation reached (level, when).
 * - grievance_transitions: the case's append-only history of status, assignment, access and escalation changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grievance_categories', function (Blueprint $table) {
            if (! Schema::hasColumn('grievance_categories', 'first_response_hours')) {
                $table->unsignedSmallInteger('first_response_hours')->nullable()->after('sla_days');
            }
            if (! Schema::hasColumn('grievance_categories', 'escalation_levels')) {
                $table->json('escalation_levels')->nullable()->after('first_response_hours');
            }
        });

        Schema::table('grievances', function (Blueprint $table) {
            if (! Schema::hasColumn('grievances', 'first_response_due_at')) {
                $table->timestamp('first_response_due_at')->nullable()->after('due_on');
            }
            if (! Schema::hasColumn('grievances', 'first_responded_at')) {
                $table->timestamp('first_responded_at')->nullable()->after('first_response_due_at');
            }
            if (! Schema::hasColumn('grievances', 'escalation_level')) {
                $table->unsignedTinyInteger('escalation_level')->default(0)->after('first_responded_at');
            }
            if (! Schema::hasColumn('grievances', 'escalated_at')) {
                $table->timestamp('escalated_at')->nullable()->after('escalation_level');
            }
        });

        if (! Schema::hasTable('grievance_transitions')) {
            Schema::create('grievance_transitions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('grievance_id')->constrained()->cascadeOnDelete();
                // status | assignment | access | escalation
                $table->string('kind', 16);
                $table->string('from_value', 32)->nullable();
                $table->string('to_value', 32)->nullable();
                $table->foreignId('from_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('to_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('via', 16)->default('user');
                $table->text('note')->nullable();
                $table->json('recipient_user_ids')->nullable();
                $table->string('operation_id', 26)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['tenant_id', 'grievance_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('grievance_transitions');

        Schema::table('grievances', function (Blueprint $table) {
            foreach (['escalated_at', 'escalation_level', 'first_responded_at', 'first_response_due_at'] as $column) {
                if (Schema::hasColumn('grievances', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('grievance_categories', function (Blueprint $table) {
            foreach (['escalation_levels', 'first_response_hours'] as $column) {
                if (Schema::hasColumn('grievance_categories', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
