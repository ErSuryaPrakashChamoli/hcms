<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Letters sent to employees to read, accept and sign (docs/architecture/letters.md, "Sent to the employee").
 *
 * - letter_signers: the employee's signature (drawn or typed), the one-time code e-mailed to them (kept only as a keyed hash)
 *   and which of their addresses the letter went to.
 * - letter_signing_requests: whether the employee must accept the letter before using HumIQ (appointment letters), and the
 *   access withdrawn when they did not accept it, with who gave it back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('letter_signers', function (Blueprint $table) {
            $table->string('email_kind', 16)->nullable();
            $table->string('signature_kind', 8)->nullable();
            $table->string('signature_disk', 32)->nullable();
            $table->string('signature_path')->nullable();
            $table->char('otp_hash', 64)->nullable();
            $table->unsignedTinyInteger('otp_tries')->default(0);
            $table->timestamp('otp_sent_at')->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->timestamp('otp_verified_at')->nullable();
        });

        Schema::table('letter_signing_requests', function (Blueprint $table) {
            $table->boolean('acceptance_required')->default(false);
            $table->timestamp('access_withdrawn_at')->nullable();
            $table->string('access_status_before', 16)->nullable();
            $table->timestamp('access_restored_at')->nullable();
            $table->foreignId('access_restored_by')->nullable()->constrained('users', indexName: 'letter_signing_access_restored_by_fk')->nullOnDelete();
            $table->index(['tenant_id', 'employee_id', 'acceptance_required'], 'letter_signing_acceptance_idx');
        });
    }

    public function down(): void
    {
        Schema::table('letter_signing_requests', function (Blueprint $table) {
            // The tenant foreign key keeps its other indexes (tenant_id, letter_id), so this one can go.
            $table->dropForeign('letter_signing_access_restored_by_fk');
            $table->dropIndex('letter_signing_acceptance_idx');
            $table->dropColumn(['acceptance_required', 'access_withdrawn_at', 'access_status_before', 'access_restored_at', 'access_restored_by']);
        });
        Schema::table('letter_signers', function (Blueprint $table) {
            $table->dropColumn(['email_kind', 'signature_kind', 'signature_disk', 'signature_path', 'otp_hash', 'otp_tries', 'otp_sent_at', 'otp_expires_at', 'otp_verified_at']);
        });
    }
};
