<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-19: HR checks every detail a recruitment system handed over, and corrects what is wrong, before the person
 * can be marked as joined. One row per joiner and section: who checked it, when, and a keyed fingerprint of what they saw
 * (no personal data), so a section that changes afterwards has to be checked again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('joiner_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('section', 32);
            $table->string('fingerprint', 64);
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('checked_at');
            $table->timestamps();

            $table->unique(['employee_id', 'section'], 'joiner_checks_section_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('joiner_checks');
    }
};
