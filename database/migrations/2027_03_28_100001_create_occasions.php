<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Special occasions (Occasions): one row per person, occasion and day, so each is greeted and announced once, and the
 * emojis colleagues send on it. Written wishes stay in birthday_wishes; `occurrence` (month * 100 + day of the occasion,
 * 0 for the yearly ones) lets a colleague congratulate someone on a second promotion in the same year. The new unique key
 * is created before the old one is dropped: on MySQL the old one serves the employee foreign key until then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('occasions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24);
            $table->date('occurs_on');
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('greeted_at')->nullable();
            $table->timestamp('announced_at')->nullable();
            $table->timestamp('cheered_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'kind', 'occurs_on'], 'occasions_once_per_day_unique');
            $table->index(['tenant_id', 'occurs_on'], 'occasions_tenant_day_index');
        });

        Schema::create('occasion_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('occasion_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('reaction', 16);
            $table->timestamps();

            $table->unique(['occasion_id', 'user_id'], 'occasion_reactions_once_unique');
        });

        Schema::table('birthday_wishes', function (Blueprint $table) {
            $table->unsignedSmallInteger('occurrence')->default(0)->after('year');
        });
        Schema::table('birthday_wishes', function (Blueprint $table) {
            $table->unique(['employee_id', 'sender_user_id', 'year', 'kind', 'occurrence'], 'birthday_wishes_once_per_occasion_unique');
        });
        Schema::table('birthday_wishes', function (Blueprint $table) {
            $table->dropUnique('birthday_wishes_once_per_kind_unique');
        });
    }

    public function down(): void
    {
        // Wishes on the new occasions have no place in the earlier schema (one per sender, recipient, year and kind).
        DB::table('birthday_wishes')->where('occurrence', '!=', 0)->delete();
        Schema::table('birthday_wishes', function (Blueprint $table) {
            $table->unique(['employee_id', 'sender_user_id', 'year', 'kind'], 'birthday_wishes_once_per_kind_unique');
        });
        Schema::table('birthday_wishes', function (Blueprint $table) {
            $table->dropUnique('birthday_wishes_once_per_occasion_unique');
        });
        Schema::table('birthday_wishes', function (Blueprint $table) {
            $table->dropColumn('occurrence');
        });
        Schema::dropIfExists('occasion_reactions');
        Schema::dropIfExists('occasions');
    }
};
