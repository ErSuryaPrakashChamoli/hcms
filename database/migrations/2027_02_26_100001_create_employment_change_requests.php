<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HCM programme (capability row B): a promotion or a reporting-manager change asked for by a manager (for a direct report)
 * or by HR, decided by an approval workflow or in the Approval Center, and applied only once approved, through
 * PromoteEmployeeAction / ChangeManagerAction (EmploymentChanges). Transfers keep their own transfer_requests.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employment_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24)->comment('promotion|manager_change');
            $table->date('effective_date');
            $table->json('changes')->nullable()->comment('promotion: position attributes to change (dimension => new id)');
            $table->foreignId('new_manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->text('pay')->nullable()->comment('promotion: the pay change asked for (encrypted)');
            $table->string('reason', 1000);
            $table->string('initiated_as', 16)->comment('manager|hr');
            $table->string('route', 16)->nullable()->comment('workflow|approval|direct');
            $table->string('status', 16)->default('pending')->comment('pending|approved|rejected|cancelled');
            $table->string('open_key', 64)->nullable()->comment('employee:kind while pending (one open request per kind)');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->foreignId('employee_position_id')->nullable()->constrained('employee_positions')->nullOnDelete();
            $table->foreignId('reporting_relationship_id')->nullable()->constrained('reporting_relationships')->nullOnDelete();
            $table->foreignId('compensation_change_id')->nullable()->constrained('compensation_changes')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'open_key'], 'ecr_open_key_unique');
            $table->index(['tenant_id', 'status'], 'ecr_tenant_status_idx');
            $table->index(['tenant_id', 'requested_by'], 'ecr_requester_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employment_change_requests');
    }
};
