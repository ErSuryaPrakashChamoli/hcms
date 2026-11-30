<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-11-29: "what if the labour law changes — how can I modify it". Whether a state charges professional tax
 * and has a labour welfare fund contribution, changed from a date on the State PT & LWF screen, on top of the India
 * compliance catalogue (database/data/compliance/reports/in.php) that ships with the release. Platform-owned (no
 * tenant), append-only: a mistaken change is undone by recording another one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('compliance_state_levies')) {
            return;
        }
        Schema::create('compliance_state_levies', function (Blueprint $table) {
            $table->id();
            $table->string('jurisdiction', 2)->default('IN');
            $table->string('state', 8);
            $table->string('levy', 8);
            $table->boolean('levied');
            $table->date('effective_from');
            $table->text('reason');
            $table->string('source_url', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_label')->nullable();
            $table->timestamps();
            $table->index(['jurisdiction', 'state', 'levy', 'effective_from'], 'compliance_state_levies_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_state_levies');
    }
};
