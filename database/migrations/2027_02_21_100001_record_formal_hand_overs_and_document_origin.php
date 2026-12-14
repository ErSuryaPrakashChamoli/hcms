<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Employee intake (docs/architecture/employee-intake.md, rms-handover-contract.md):
 * - recruitment_hand_overs: the recruitment system's formal hand-over of a selected candidate (candidate.handed_over) —
 *   its reference, when it was made and when the recruitment-side preboarding was completed;
 * - employee_documents: where a document came from (source, e.g. rms; the sender's own document reference) and its SHA-256,
 *   taken for every stored file so a copy can be proved to be the one received.
 * Additive and nullable: existing rows keep their meaning (no source = filed in HumIQ).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recruitment_hand_overs', function (Blueprint $table) {
            $table->string('handover_reference', 191)->nullable()->after('requisition_reference');
            $table->timestamp('handed_over_at')->nullable()->after('offer_accepted_at');
            $table->timestamp('preboarding_completed_at')->nullable()->after('handed_over_at');
        });

        Schema::table('employee_documents', function (Blueprint $table) {
            $table->char('sha256', 64)->nullable()->after('size_bytes');
            $table->string('source', 32)->nullable()->after('sha256');
            $table->string('source_reference', 191)->nullable()->after('source');
            $table->index(['tenant_id', 'source', 'source_reference'], 'employee_documents_source_index');
        });
    }

    public function down(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropIndex('employee_documents_source_index');
            $table->dropColumn(['sha256', 'source', 'source_reference']);
        });

        Schema::table('recruitment_hand_overs', function (Blueprint $table) {
            $table->dropColumn(['handover_reference', 'handed_over_at', 'preboarding_completed_at']);
        });
    }
};
