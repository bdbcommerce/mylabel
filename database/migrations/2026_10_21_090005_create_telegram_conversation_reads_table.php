<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        /*
         * Per staff user read marker of a Telegram conversation (user, 2026-10-23): the last message id they have seen.
         * Unread = incoming messages above it (telegram_conversations.last_inbound_message_id makes the sidebar badge
         * a single pass over conversations).
         */
        Schema::create('telegram_conversation_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_message_id')->default(0);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'telegram_conversation_id'], 'tg_reads_user_conversation_unique');
            $table->index('telegram_conversation_id', 'tg_reads_conversation_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('telegram_conversation_reads');
    }
};
