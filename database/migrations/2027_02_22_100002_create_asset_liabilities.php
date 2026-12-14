<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Capability matrix row L ("no loss / damage liability or recovery; a lost asset drops out of exit clearance"): what an
 * employee owes for an asset lost or returned damaged.
 *
 * pending (reported, amount still to assess — raised automatically when an assigned asset is reported lost) → open (an
 * assessed amount, reason and optional evidence file) → recovered (through the approved full and final settlement, or
 * directly with a reference) or waived (with a reason). While pending or open it keeps the employee's asset clearance
 * open, and an open one is a deduction line of the full and final settlement. `open_key` ("asset:<id>") is set while
 * pending or open, unique per tenant: one live charge per asset. Rows are never deleted; every change is audited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_liabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_assignment_id')->nullable()->constrained('asset_assignments', 'id', 'asset_liabilities_assignment_fk')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('status', 16)->default('pending');
            $table->decimal('amount', 14, 2)->nullable();
            $table->text('reason')->nullable();
            $table->string('evidence_path')->nullable();
            $table->string('evidence_name')->nullable();
            $table->string('open_key', 64)->nullable();
            $table->foreignId('raised_by')->nullable()->constrained('users', 'id', 'asset_liabilities_raised_by_fk')->nullOnDelete();
            $table->foreignId('assessed_by')->nullable()->constrained('users', 'id', 'asset_liabilities_assessed_by_fk')->nullOnDelete();
            $table->timestamp('assessed_at')->nullable();
            $table->string('recovered_via', 16)->nullable();
            $table->foreignId('final_settlement_id')->nullable()->constrained('final_settlements', 'id', 'asset_liabilities_settlement_fk')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users', 'id', 'asset_liabilities_closed_by_fk')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_note', 1000)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'open_key'], 'asset_liabilities_open_unique');
            $table->index(['tenant_id', 'employee_id', 'status'], 'asset_liabilities_employee_status_index');
            $table->index(['tenant_id', 'asset_id'], 'asset_liabilities_asset_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_liabilities');
    }
};
