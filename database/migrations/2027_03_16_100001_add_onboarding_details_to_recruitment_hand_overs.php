<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Recruitment hand-over contract 1.3 (docs/api/rms-handover-contract.md §4a): the joiner's own details as the recruitment
 * system collected them before handing over (personal, addresses, contacts, family, education, earlier employment,
 * statutory numbers). Encrypted; kept only until the hire ends (RecruitmentHandOver). `onboarding_records` holds which
 * HumIQ records they were filed as (ids and fingerprints, no personal data). Additive and nullable: earlier hand-overs
 * have neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recruitment_hand_overs', function (Blueprint $table) {
            $table->longText('onboarding')->nullable()->after('manager');
            $table->json('onboarding_records')->nullable()->after('onboarding');
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_hand_overs', function (Blueprint $table) {
            $table->dropColumn(['onboarding', 'onboarding_records']);
        });
    }
};
