<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Capability matrix row J: a current employee's application to an internal opening. applied → shortlisted → interview →
 * selected, or rejected / withdrawn (final). `active_key` ("<opening>:<employee>") is set while the application is
 * live and cleared when it is rejected or withdrawn, unique per tenant: one live application per person and opening,
 * even under a double click. `manager_informed` records whether the organisation setting told (and showed) the
 * applicant's manager at the time of applying. A selection may hand over to an employment transfer request
 * (`transfer_request_id`); nothing here changes employment. Never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('internal_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('internal_opening_id')->constrained(indexName: 'internal_applications_opening_fk')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained(indexName: 'internal_applications_employee_fk')->cascadeOnDelete();
            $table->text('note')->nullable();
            $table->string('status', 16)->default('applied');
            $table->string('active_key', 64)->nullable();
            $table->boolean('manager_informed')->default(false);
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('status_changed_by')->nullable()->constrained('users', indexName: 'internal_applications_changed_by_fk')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->string('status_note', 1000)->nullable();
            $table->foreignId('transfer_request_id')->nullable()->constrained(indexName: 'internal_applications_transfer_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'active_key'], 'internal_applications_active_unique');
            $table->index(['tenant_id', 'internal_opening_id', 'status'], 'internal_applications_opening_index');
            $table->index(['tenant_id', 'employee_id'], 'internal_applications_employee_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_applications');
    }
};
