<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Recruitment hand-over contract 1.2 (docs/api/rms-handover-contract.md): besides the yearly CTC the recruitment system
 * sends how much of it is variable and the one-time joining bonus beside it. Encrypted like offered_ctc (text columns).
 * Additive and nullable: hand-overs made before 1.2 have neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recruitment_hand_overs', function (Blueprint $table) {
            $table->text('offered_variable_pay')->nullable()->after('offered_ctc');
            $table->text('offered_joining_bonus')->nullable()->after('offered_variable_pay');
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_hand_overs', function (Blueprint $table) {
            $table->dropColumn(['offered_variable_pay', 'offered_joining_bonus']);
        });
    }
};
