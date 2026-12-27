<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Messages and calls between colleagues (docs/architecture/chat-and-calls.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10); // direct | group
            $table->string('name', 80)->nullable();
            // The two people of a direct conversation, lower user id first: one conversation per pair.
            $table->string('direct_key', 41)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'direct_key'], 'chat_conversations_direct_unique');
        });

        Schema::create('chat_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_admin')->default(false);
            $table->unsignedBigInteger('last_read_id')->default(0);
            // Someone added to a group sees what is written from then on.
            $table->unsignedBigInteger('sees_after_id')->default(0);
            $table->timestamp('left_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id'], 'chat_members_person_unique');
            $table->index(['user_id', 'left_at'], 'chat_members_user_index');
        });

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 10)->default('text'); // text | note | call
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'id'], 'chat_messages_page_index');
        });

        Schema::create('chat_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'ended_at'], 'chat_calls_open_index');
            $table->index(['ended_at'], 'chat_calls_ended_index');
        });

        Schema::create('chat_call_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('call_id')->constrained('chat_calls')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 10); // ringing | joined | declined | missed | left
            // The browser tab the person is in the call with.
            $table->string('session', 36)->nullable();
            $table->boolean('muted')->default(false);
            $table->timestamp('rung_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();

            $table->unique(['call_id', 'user_id'], 'chat_call_participants_person_unique');
            $table->index(['user_id', 'status'], 'chat_call_participants_user_index');
        });

        // What two browsers tell each other to connect (WebRTC offers, answers and routes); gone once received.
        Schema::create('chat_call_signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('call_id')->constrained('chat_calls')->cascadeOnDelete();
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('from_session', 36);
            $table->string('to_session', 36);
            $table->string('kind', 10); // offer | answer | ice
            $table->mediumText('payload');
            $table->timestamps();

            $table->index(['to_user_id', 'to_session'], 'chat_call_signals_inbox_index');
        });
    }

    public function down(): void
    {
        foreach (['chat_call_signals', 'chat_call_participants', 'chat_calls', 'chat_messages', 'chat_members', 'chat_conversations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
