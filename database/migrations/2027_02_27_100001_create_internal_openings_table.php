<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Capability matrix row J ("internal mobility is an interest record only"): an internal opening — a role (ideally a vacant
 * seat of a Workforce position) offered to current employees only. Never a recruitment record: no outside people, no
 * offers. The organisation columns are copied from the position (or the unit chosen) for access scoping and for the
 * transfer request a selection hands over to.
 *
 * - eligibility: {min_tenure_months, grade_ids, exclude_on_notice, exclude_on_improvement_plan, conditions, match};
 * - visibility: all | units; visibility_rules are the chosen units as [column, id] pairs (derived when published);
 * - status: draft → open → closed, or cancelled. Never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('internal_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('position_id')->nullable()->constrained(indexName: 'internal_openings_position_fk')->nullOnDelete();
            $table->foreignId('designation_id')->constrained(indexName: 'internal_openings_designation_fk')->restrictOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignId('company_id')->nullable()->constrained(indexName: 'internal_openings_company_fk')->nullOnDelete();
            $table->foreignId('organisation_node_id')->nullable()->constrained(indexName: 'internal_openings_node_fk')->nullOnDelete();
            $table->foreignId('business_unit_id')->nullable()->constrained(indexName: 'internal_openings_business_unit_fk')->nullOnDelete();
            $table->foreignId('division_id')->nullable()->constrained(indexName: 'internal_openings_division_fk')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained(indexName: 'internal_openings_department_fk')->nullOnDelete();
            $table->foreignId('team_id')->nullable()->constrained(indexName: 'internal_openings_team_fk')->nullOnDelete();
            $table->foreignId('location_id')->nullable()->constrained(indexName: 'internal_openings_location_fk')->nullOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained(indexName: 'internal_openings_grade_fk')->nullOnDelete();
            $table->foreignId('employment_type_id')->nullable()->constrained(indexName: 'internal_openings_employment_type_fk')->nullOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained(indexName: 'internal_openings_cost_centre_fk')->nullOnDelete();
            $table->foreignId('hiring_manager_id')->nullable()->constrained('employees', indexName: 'internal_openings_hiring_manager_fk')->nullOnDelete();
            $table->json('eligibility')->nullable();
            $table->string('visibility', 16)->default('all');
            $table->json('visible_node_ids')->nullable();
            $table->json('visibility_rules')->nullable();
            $table->date('opens_on');
            $table->date('closes_on');
            $table->string('status', 16)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users', indexName: 'internal_openings_created_by_fk')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users', indexName: 'internal_openings_published_by_fk')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users', indexName: 'internal_openings_closed_by_fk')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 500)->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'closes_on'], 'internal_openings_status_index');
            $table->index(['tenant_id', 'position_id'], 'internal_openings_position_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_openings');
    }
};
