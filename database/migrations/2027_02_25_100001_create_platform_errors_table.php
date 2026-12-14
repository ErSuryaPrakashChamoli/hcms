<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operability (HCM programme M6): one row per distinct error (fingerprint = class + location + normalised message), written
 * by the error reporter (ErrorTracker) for web, queue and console. Platform-level: last_tenant_id is a diagnostic label with
 * no foreign key, so a deleted tenant's failing job can never make the write fail. The message and sample are redacted
 * before they are stored. alert_pending marks a row whose alert (new, spike, regressed) humiq:errors:alert has to send.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_errors', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 64)->unique();
            $table->string('exception_class', 255);
            $table->string('message', 1000);
            $table->string('file', 500);
            $table->unsignedInteger('line')->default(0);
            $table->string('status', 16)->default('open'); // open | resolved
            $table->unsignedBigInteger('occurrences')->default(0);
            // An explicit default: on MariaDB without explicit_defaults_for_timestamp, the first bare NOT NULL timestamp
            // would otherwise be given ON UPDATE CURRENT_TIMESTAMP and lose the first sighting at every count.
            $table->timestamp('first_seen_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();
            $table->string('environment', 32);
            $table->unsignedBigInteger('last_tenant_id')->nullable();
            $table->string('last_source', 16); // web | queue | console
            $table->string('last_context', 255)->nullable(); // route, job or command
            $table->json('sample')->nullable();
            $table->timestamp('window_started_at')->nullable();
            $table->unsignedInteger('window_count')->default(0);
            $table->string('alert_pending', 16)->nullable(); // new | spike | regressed
            $table->timestamp('alerted_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'last_seen_at']);
            $table->index('last_seen_at');
            $table->index('alert_pending');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_errors');
    }
};
