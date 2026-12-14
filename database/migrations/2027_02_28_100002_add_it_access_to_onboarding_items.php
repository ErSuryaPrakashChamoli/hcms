<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Onboarding IT access: an onboarding item of type it_access names the systems to set up for the joiner
 * (onboarding_template_items.it_systems, chosen from onboarding.it_access.systems); its task keeps one row per system
 * (onboarding_tasks.it_access: system, given_by, given_at) — only that access was given, by whom and when. No password,
 * user name or other credential is ever stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('onboarding_template_items', 'it_systems')) {
            Schema::table('onboarding_template_items', function (Blueprint $table) {
                $table->json('it_systems')->nullable()->after('declaration_text');
            });
        }
        if (! Schema::hasColumn('onboarding_tasks', 'it_access')) {
            Schema::table('onboarding_tasks', function (Blueprint $table) {
                $table->json('it_access')->nullable()->after('declaration_text');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('onboarding_tasks', 'it_access')) {
            Schema::table('onboarding_tasks', fn (Blueprint $table) => $table->dropColumn('it_access'));
        }
        if (Schema::hasColumn('onboarding_template_items', 'it_systems')) {
            Schema::table('onboarding_template_items', fn (Blueprint $table) => $table->dropColumn('it_systems'));
        }
    }
};
