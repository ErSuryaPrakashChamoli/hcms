<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Learning certificate numbers longer than 32 characters (2026-12-17).
 *
 * The number column held 32 characters, but an external credential is stored as "EXT-" and a number of up to 64 (a
 * Credly badge id alone is 36), and a certificate issued on completion is CERT-{course code}-{yyyymm}-{employee code},
 * which reaches 44 with codes like DATA-PRIVACY-2026 and MKE-HYD-000123. MariaDB refused both ("Data too long"); the
 * SQLite tests did not notice. 100 holds the longest number either path builds (tests/Support/ColumnLimits.php keeps the
 * tests honest about it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_certificates', function (Blueprint $table) {
            $table->string('number', 100)->change();
        });
    }

    public function down(): void
    {
        $longer = DB::table('learning_certificates')->whereRaw('LENGTH(number) > 32')->count();
        if ($longer > 0) {
            throw new RuntimeException("{$longer} learning certificate number(s) are longer than 32 characters; narrowing the column would refuse them. Leave the column at 100.");
        }
        Schema::table('learning_certificates', function (Blueprint $table) {
            $table->string('number', 32)->change();
        });
    }
};
