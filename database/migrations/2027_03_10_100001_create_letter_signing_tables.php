<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documents and letters: e-signature of issued letters (docs/architecture/letters.md, "E-signature").
 *
 * - letter_signing_requests: one request to sign an issued letter, through a driver (`humiq` = the built-in simple
 *   electronic signature; an external provider's adapter otherwise). It keeps the SHA-256 of the issued letter at start,
 *   and once every signer has signed, the signed PDF (the letter and its evidence certificate) with its own SHA-256 — a new
 *   file, never the issued one. `open_letter_id` is the letter's id while the request is open and null after: unique, so a
 *   letter never has two open requests, even under a race.
 * - letter_signers: the people who sign, in order (people signing for the company first, then the employee when asked),
 *   with the evidence of each signature: typed name, consent and its version, time, IP address, browser and the hash of
 *   the letter they signed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('letter_signing_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('letter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('open_letter_id')->nullable()->unique();
            $table->string('driver', 24);
            $table->string('provider_reference', 191)->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('document_id')->nullable()->constrained('employee_documents')->nullOnDelete();
            $table->char('document_sha256', 64);
            $table->boolean('employee_signs')->default(false);
            $table->timestamp('expires_at');
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('close_reason', 500)->nullable();
            $table->string('signed_file_disk', 32)->nullable();
            $table->string('signed_file_path')->nullable();
            $table->char('signed_sha256', 64)->nullable();
            $table->foreignId('signed_document_id')->nullable()->constrained('employee_documents')->nullOnDelete();
            $table->json('certificate')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'letter_id']);
            $table->index(['tenant_id', 'status', 'expires_at']);
            $table->index(['driver', 'provider_reference']);
        });

        Schema::create('letter_signers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('letter_signing_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->string('kind', 16);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->string('typed_name')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('consent_version', 32)->nullable();
            $table->text('consent_text')->nullable();
            $table->string('decline_reason', 500)->nullable();
            $table->char('document_sha256', 64)->nullable();
            $table->string('provider_reference', 191)->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['letter_signing_request_id', 'position']);
            $table->index(['tenant_id', 'user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('letter_signers');
        Schema::dropIfExists('letter_signing_requests');
    }
};
