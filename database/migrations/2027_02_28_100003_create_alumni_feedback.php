<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alumni feedback: what a former employee says about the company from the alumni portal — an overall rating (1–5), an
 * optional comment, and the answers to the alumni feedback template's questions (a copy of the questions is kept, so
 * changing the template never changes answers already given). HR reads only grouped results (small groups suppressed).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('alumni_feedback')) {
            return;
        }
        Schema::create('alumni_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('alumni_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('feedback_template_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comments')->nullable();
            $table->json('questions')->nullable();
            $table->json('answers')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['alumni_profile_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alumni_feedback');
    }
};
