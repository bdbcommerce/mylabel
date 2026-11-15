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
         * Telegram Business connections of the assistant bot (user, 2026-10-21): the company's main Telegram account
         * connects the bot under Settings → Telegram Business → Chatbots. Only connections whose owner id is listed in
         * TELEGRAM_BUSINESS_ACCOUNT_IDS are trusted (TelegramBusinessConnection::isTrusted); messages through any other
         * (or a disabled) connection are ignored.
         */
        Schema::create('telegram_business_connections', function (Blueprint $table) {
            $table->id();
            $table->string('connection_id', 128)->unique();
            // The business account owner (Telegram user id) and the bot's private chat with them.
            $table->unsignedBigInteger('telegram_user_id')->index();
            $table->unsignedBigInteger('user_chat_id')->nullable();
            $table->string('owner_name')->nullable();
            $table->string('owner_username')->nullable();
            $table->boolean('can_reply')->default(false);
            $table->boolean('is_enabled')->default(true);
            // Telegram's BusinessBotRights object, as sent.
            $table->json('rights')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('telegram_business_connections');
    }
};
