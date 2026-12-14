<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropColumn('hash_scheme');
        });
    }
};
