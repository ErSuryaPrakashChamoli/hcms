<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Employee documents governance: a legal hold on one document (when, by whom, why) that stops retention and deletion, and
 * when retention deleted the file (the row, its metadata and its audit trail are kept). Additive and nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->timestamp('legal_hold_at')->nullable()->after('upload_comment');
            $table->foreignId('legal_hold_by')->nullable()->after('legal_hold_at')->constrained('users')->nullOnDelete();
            $table->string('legal_hold_reason', 500)->nullable()->after('legal_hold_by');
            $table->timestamp('file_deleted_at')->nullable()->after('legal_hold_reason');
            $table->index(['tenant_id', 'document_type_id', 'status'], 'employee_documents_type_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropIndex('employee_documents_type_status_index');
            $table->dropConstrainedForeignId('legal_hold_by');
            $table->dropColumn(['legal_hold_at', 'legal_hold_reason', 'file_deleted_at']);
        });
    }
};
