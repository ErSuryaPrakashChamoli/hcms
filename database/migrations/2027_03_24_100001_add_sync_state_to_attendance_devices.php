<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-22: HumIQ reads EasyTime Pro punches itself. Where the last read stopped (the last row id), when it ran and
 * what it found sit beside the device's settings, so a settings save never rewinds it and a read is not an audit entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->json('sync_state')->nullable()->after('settings');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->dropColumn('sync_state');
        });
    }
};
