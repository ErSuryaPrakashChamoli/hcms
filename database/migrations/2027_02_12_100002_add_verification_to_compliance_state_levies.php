<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-11-29 statutory audit (AUD-01, owner-approved R2): a state starting or stopping PT / LWF is a statutory change, so
 * it gets the rule versions' maker-checker — recorded as pending, applied to payroll only once a second platform
 * administrator verifies it (or rejects it, with the reason). Existing rows (recorded before this control) count as
 * verified by their author, as they were applied.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('compliance_state_levies', 'status')) {
            return;
        }
        Schema::table('compliance_state_levies', function (Blueprint $table) {
            $table->string('status', 16)->default('pending')->after('source_url');
            $table->foreignId('verified_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->string('verified_by_label')->nullable()->after('verified_by');
            $table->timestamp('verified_at')->nullable()->after('verified_by_label');
            $table->text('verification_notes')->nullable()->after('verified_at');
            $table->index(['status'], 'compliance_state_levies_status');
        });
        DB::table('compliance_state_levies')->update(['status' => 'verified', 'verified_at' => DB::raw('created_at'), 'verification_notes' => 'Recorded before the second-administrator check existed.']);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('compliance_state_levies', 'status')) {
            return;
        }
        Schema::table('compliance_state_levies', function (Blueprint $table) {
            $table->dropIndex('compliance_state_levies_status');
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['status', 'verified_by_label', 'verified_at', 'verification_notes']);
        });
    }
};
