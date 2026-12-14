<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Employee documents governance (docs/architecture/phase-6-lifecycle-onboarding.md, "Restricted document types and retention"):
 * - access_restricted / access_role_ids: a document type (medical, disciplinary, background check) whose documents only the
 *   listed roles see (the employee themself still follows employee_can_view);
 * - retention_basis / retention_months / retention_action: keep a document N months after its expiry, after a newer
 *   version replaced it, or after upload, then archive it or delete its file (the record and its audit trail stay).
 * Additive: no type is restricted and no type has a retention rule, so nothing changes until an administrator sets one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->boolean('access_restricted')->default(false)->after('required_with_field');
            $table->json('access_role_ids')->nullable()->after('access_restricted')->comment('roles that see the documents when restricted');
            $table->string('retention_basis', 16)->nullable()->after('access_role_ids')->comment('expiry, superseded, upload; null = keep');
            $table->unsignedSmallInteger('retention_months')->nullable()->after('retention_basis');
            $table->string('retention_action', 16)->nullable()->after('retention_months')->comment('archive, delete_file');
        });
    }

    public function down(): void
    {
        Schema::table('document_types', fn (Blueprint $table) => $table->dropColumn(['access_restricted', 'access_role_ids', 'retention_basis', 'retention_months', 'retention_action']));
    }
};
