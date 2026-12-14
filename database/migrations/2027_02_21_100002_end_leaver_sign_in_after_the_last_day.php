<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Programme M3 (security S3): a leaver's sign-in ends once the last working day has passed, even while the exit is still
 * open (clearance, settlement). When it ended is kept on the exit so a later withdrawal can give it back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exit_cases', function (Blueprint $table) {
            $table->timestamp('access_ended_at')->nullable()->after('completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('exit_cases', function (Blueprint $table) {
            $table->dropColumn('access_ended_at');
        });
    }
};
