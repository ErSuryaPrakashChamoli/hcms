<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-28: the first salary of a joiner is approved in the recruitment system and arrives with the hand-over.
 * Nobody here proposed it, so compensation_changes.proposed_by may be empty (source `agreed_offer` only).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compensation_changes', fn (Blueprint $table) => $table->unsignedBigInteger('proposed_by')->nullable()->change());
    }

    /** Fails while salaries from recruitment are on record: they have no proposer to name. */
    public function down(): void
    {
        Schema::table('compensation_changes', fn (Blueprint $table) => $table->unsignedBigInteger('proposed_by')->nullable(false)->change());
    }
};
