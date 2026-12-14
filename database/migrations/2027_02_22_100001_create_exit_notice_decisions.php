<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit finding C7 (exit policy `notice_buyout_allowed` was never read): HR's decision on a resignation's notice shortfall.
 *
 * - `buyout`: the employee pays the shortfall — the full and final settlement carries a NOTICE_BUYOUT deduction on the
 *   exit policy's own recovery rule (else gross ÷ 30), even where the shortfall is otherwise not recovered. Only where the
 *   employee's exit policy allows a buy-out.
 * - `waiver`: the organisation waives the shortfall — no shortfall recovery line at all.
 *
 * pending (only when exit.notice_decision.requires_approval is on) → in_force, or rejected; an in-force or pending decision
 * may be cancelled (called off, or replaced by a later one). `open_key` is "case:<id>" while in force and "case:<id>:pending"
 * while waiting, unique per tenant: one decision in force and one waiting per exit, even under a race. Never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exit_notice_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exit_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->unsignedSmallInteger('shortfall_days')->default(0);
            $table->string('reason', 500);
            $table->string('status', 16)->default('in_force');
            $table->string('open_key', 64)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users', 'id', 'exit_notice_decisions_recorded_by_fk')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'exit_notice_decisions_decided_by_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users', 'id', 'exit_notice_decisions_cancelled_by_fk')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'open_key'], 'exit_notice_decisions_open_unique');
            $table->index(['tenant_id', 'status'], 'exit_notice_decisions_status_index');
            $table->index(['tenant_id', 'exit_case_id'], 'exit_notice_decisions_case_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exit_notice_decisions');
    }
};
