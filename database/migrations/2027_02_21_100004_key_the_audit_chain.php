<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * HCM programme M6 (audit S6): each audit event records how its hash was made. Null = the original unkeyed SHA-256
 * (events written before this); "hmac1:<key id>" = HMAC-SHA256 with the chain key. Existing rows are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->string('hash_scheme', 24)->nullable()->after('hash');
        });
    }

    /**
     * Acceptance closure (staging rollback rehearsal): once keyed events exist, the column is the only record of how
     * their hashes were made. Dropping it would leave the chain unverifiable for good, so the rollback refuses: older
     * code ignores the column (keep it) or the pre-release backup is restored (runbook section 5).
     */
    public function down(): void
    {
        $keyed = DB::table('audit_events')->whereNotNull('hash_scheme')->count();
        if ($keyed > 0) {
            throw new RuntimeException("Not rolled back: {$keyed} audit events are keyed (hash_scheme). Dropping the column would make the audit chain unverifiable. Keep this column (older code ignores it) or restore the pre-release backup.");
        }
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropColumn('hash_scheme');
        });
    }
};
