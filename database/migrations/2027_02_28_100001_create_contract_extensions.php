<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fixed-term contracts: every extension of a contract's end date, kept as history. A row covers the extended period
 * (effective_from = the day after the previous end date, effective_to = the new end date) and is never deleted; the
 * contract's own end_date is changed only when an extension is approved (audited before → after). `open_key`
 * ("contract:<id>") is set while an extension waits for approval and is unique per tenant: one open extension per
 * contract, even under a race. A letter drafted for the extension is linked once it exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contract_extensions')) {
            return;
        }
        Schema::create('contract_extensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('previous_end_date');
            $table->date('new_end_date');
            $table->date('effective_from');
            $table->date('effective_to');
            $table->string('reason', 500);
            $table->string('status', 16)->default('pending');
            $table->string('open_key', 64)->nullable();
            $table->foreignId('letter_template_id')->nullable()->constrained('letter_templates', 'id', 'contract_extensions_template_fk')->nullOnDelete();
            $table->foreignId('letter_id')->nullable()->constrained('letters', 'id', 'contract_extensions_letter_fk')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users', 'id', 'contract_extensions_requested_by_fk')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'contract_extensions_decided_by_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'open_key'], 'contract_extensions_open_unique');
            $table->index(['tenant_id', 'employee_contract_id'], 'contract_extensions_contract_index');
            $table->index(['tenant_id', 'status'], 'contract_extensions_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_extensions');
    }
};
