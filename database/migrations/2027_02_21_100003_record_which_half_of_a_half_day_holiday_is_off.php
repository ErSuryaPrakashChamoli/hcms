<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * HCM programme M5 (audit C6): a half-day holiday is off for one half only. Null on a half-day holiday means the second
 * half (the usual early closing); the column means nothing on a full holiday.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('holidays', function (Blueprint $table) {
            $table->string('half_day_session', 12)->nullable()->after('is_half_day');
        });
    }

    public function down(): void
    {
        Schema::table('holidays', function (Blueprint $table) {
            $table->dropColumn('half_day_session');
        });
    }
};
