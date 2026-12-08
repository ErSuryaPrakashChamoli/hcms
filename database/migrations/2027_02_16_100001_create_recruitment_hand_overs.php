<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RMS → HumIQ integration (docs/architecture/rms-integration.md).
 *
 * - recruitment_hand_overs: one row per recruitment application an integration handed over — the RMS references, the
 *   offer as RMS reports it (offered pay encrypted, draft information only), the joiner HumIQ created or linked, and
 *   per-field event times so an older event never overwrites a newer value.
 * - inbound_events: the RMS reference and HumIQ employee each event concerns (monitoring), and the review questions /
 *   answers of an event parked as "needs review" (status needs_review).
 * - integration_systems.last_tested_at: the last authenticated `connection.test` (no event row is written for a test).
 * - webhook_endpoints.integration_system_id: an endpoint bound to one integration receives only the employees that
 *   integration handed over; webhook_deliveries.subject_key orders such an endpoint's deliveries per employee.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_hand_overs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_system_id')->constrained('integration_systems', indexName: 'recruitment_hand_overs_system_fk')->restrictOnDelete();
            $table->string('candidate_reference', 191);
            $table->string('application_reference', 191);
            $table->string('offer_reference', 191)->nullable();
            $table->string('requisition_reference', 191)->nullable();
            $table->foreignId('person_id')->nullable()->constrained('people', indexName: 'recruitment_hand_overs_person_fk')->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees', indexName: 'recruitment_hand_overs_employee_fk')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->boolean('returning')->default(false);
            $table->string('offer_status', 16)->nullable();
            $table->dateTime('offer_released_at')->nullable();
            $table->dateTime('offer_accepted_at')->nullable();
            $table->date('expected_joining_date')->nullable();
            $table->text('offered_ctc')->nullable();
            $table->string('offer_currency', 3)->nullable();
            $table->string('salary_template', 191)->nullable();
            $table->unsignedBigInteger('salary_structure_id')->nullable();
            $table->json('position')->nullable();
            $table->json('position_ids')->nullable();
            $table->json('manager')->nullable();
            $table->json('documents')->nullable();
            $table->json('field_versions')->nullable();
            $table->string('not_joined_reason', 64)->nullable();
            $table->string('last_event_type', 64)->nullable();
            $table->dateTime('last_event_at')->nullable();
            $table->unsignedBigInteger('last_inbound_event_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'integration_system_id', 'application_reference'], 'recruitment_hand_overs_application_unique');
            $table->index(['tenant_id', 'integration_system_id', 'candidate_reference'], 'recruitment_hand_overs_candidate_index');
            $table->index(['tenant_id', 'integration_system_id', 'offer_reference'], 'recruitment_hand_overs_offer_index');
            $table->index(['tenant_id', 'status'], 'recruitment_hand_overs_status_index');
        });

        Schema::table('inbound_events', function (Blueprint $table) {
            $table->string('subject_reference', 191)->nullable()->after('correlation_id');
            $table->foreignId('employee_id')->nullable()->after('subject_reference')->constrained('employees', indexName: 'inbound_events_employee_fk')->nullOnDelete();
            $table->json('review')->nullable()->after('result');
            $table->json('review_answers')->nullable()->after('review');
            $table->index(['tenant_id', 'integration_system_id', 'subject_reference'], 'inbound_events_subject_index');
        });

        Schema::table('integration_systems', function (Blueprint $table) {
            $table->timestamp('last_tested_at')->nullable()->after('secret_rotated_at');
        });

        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->foreignId('integration_system_id')->nullable()->after('tenant_id')->constrained('integration_systems', indexName: 'webhook_endpoints_integration_fk')->nullOnDelete();
        });

        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->string('subject_key', 100)->nullable()->after('correlation_id');
            $table->index(['webhook_endpoint_id', 'subject_key'], 'webhook_deliveries_subject_index');
        });
    }

    public function down(): void
    {
        // SQLite drops a foreign key only by its columns (it rebuilds the table); MySQL by the name given above.
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->dropIndex('webhook_deliveries_subject_index');
            $table->dropColumn('subject_key');
        });

        Schema::table('webhook_endpoints', function (Blueprint $table) use ($sqlite) {
            $table->dropForeign($sqlite ? ['integration_system_id'] : 'webhook_endpoints_integration_fk');
            $table->dropColumn('integration_system_id');
        });

        Schema::table('integration_systems', function (Blueprint $table) {
            $table->dropColumn('last_tested_at');
        });

        Schema::table('inbound_events', function (Blueprint $table) use ($sqlite) {
            $table->dropIndex('inbound_events_subject_index');
            $table->dropForeign($sqlite ? ['employee_id'] : 'inbound_events_employee_fk');
            $table->dropColumn(['subject_reference', 'employee_id', 'review', 'review_answers']);
        });

        Schema::dropIfExists('recruitment_hand_overs');
    }
};
