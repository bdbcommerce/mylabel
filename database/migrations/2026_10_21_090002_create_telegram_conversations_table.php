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
        /**
         * One chat: a person's private chat with the main account through a Business connection (source main_profile)
         * or with the assistant bot (source bot). Read-only in the CRM (user, 2026-10-21).
         */
        Schema::create('telegram_conversations', function (Blueprint $table) {
            $table->id();
            // App\Enums\TelegramSource: main_profile | bot.
            $table->string('source', 16);
            $table->foreignId('telegram_business_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('chat_id');
            // "bot:{chat}" or "main:{connection}:{chat}": one row per chat, also under concurrent webhook deliveries.
            $table->string('chat_key', 160)->unique();
            // The other person in the chat (never the main account owner).
            $table->foreignId('telegram_account_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('messages_count')->default(0);
            $table->timestamp('last_message_at')->nullable()->index();
            // Highest telegram_messages.id of an incoming message: unread = above the viewer's read marker.
            $table->unsignedBigInteger('last_inbound_message_id')->nullable();
            $table->timestamps();

            $table->index(['telegram_account_id', 'last_message_at'], 'tg_conversations_account_last_message_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('telegram_conversations');
    }
};
