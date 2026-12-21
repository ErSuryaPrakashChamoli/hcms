<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-21: a salary structure says whether the company's PF (with its administration and EDLI charges) and the
 * statutory bonus are part of the CTC or over it. Every version already there stays as it is paid: PF part of it, the bonus
 * over it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_structure_versions', function (Blueprint $table) {
            $table->boolean('pf_in_ctc')->default(true)->after('ctc_mode');
            $table->boolean('bonus_in_ctc')->default(false)->after('pf_in_ctc');
        });
    }

    public function down(): void
    {
        Schema::table('salary_structure_versions', function (Blueprint $table) {
            $table->dropColumn(['pf_in_ctc', 'bonus_in_ctc']);
        });
    }
};
