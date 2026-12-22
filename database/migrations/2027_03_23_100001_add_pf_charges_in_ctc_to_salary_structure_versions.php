<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-22: a salary structure says whether the PF administration and EDLI charges are part of the CTC or over it,
 * where the company's PF is part of it. Every version already there stays as it is paid: the charges part of the CTC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_structure_versions', function (Blueprint $table) {
            $table->boolean('pf_charges_in_ctc')->default(true)->after('bonus_in_ctc');
        });
    }

    public function down(): void
    {
        Schema::table('salary_structure_versions', function (Blueprint $table) {
            $table->dropColumn('pf_charges_in_ctc');
        });
    }
};
