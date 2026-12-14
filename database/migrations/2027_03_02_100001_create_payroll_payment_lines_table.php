<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salary payment reconciliation: one payment line per employee of a finalized payroll run — the net pay HumIQ owes,
 * how it is paid, the bank account it goes to (masked, plus a keyed hash to match the bank's response file), and what
 * the bank said: pending, paid (with the UTR and date), failed or returned (with the reason), or on hold. A failed or
 * returned line is re-issued in a bank file of its own (attempt + 1); earlier attempts stay in `history`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_payment_lines')) {
            return;
        }
        Schema::create('payroll_payment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_entry_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('pay_mode', 32)->default('online_transfer');
            $table->string('account_reference', 32)->nullable();
            $table->string('account_hash', 64)->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->string('bank_reference', 100)->nullable();
            $table->date('paid_on')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at')->nullable();
            $table->json('history')->nullable();
            $table->timestamps();

            $table->unique(['payroll_run_id', 'employee_id']);
            $table->index(['tenant_id', 'payroll_run_id', 'status']);
            $table->index(['payroll_run_id', 'account_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payment_lines');
    }
};
