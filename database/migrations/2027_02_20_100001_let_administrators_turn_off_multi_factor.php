<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-11: an administrator can turn multi-factor authentication off for any one person (MultiFactor::turnOff).
 * Set = this person is never asked to set up an authenticator, whatever their organisation or the platform requires;
 * who did it and why is on the audit trail. Null = the usual rules apply.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('mfa_turned_off_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('mfa_turned_off_at');
        });
    }
};
