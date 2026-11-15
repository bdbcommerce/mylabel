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
         * Every Telegram person who wrote to the main account (Business) or to the assistant bot: one row per Telegram
         * user id. Links to the CRM user once known (share-contact in the bot, or users.telegram_chat_id), to the lead
         * created on an unknown person's first message, and remembers the one-time greeting.
         */
        Schema::create('telegram_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('telegram_user_id')->unique();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('username')->nullable();
            $table->string('language_code', 16)->nullable();
            $table->boolean('is_bot')->default(false);
            // Digits only, from the bot's share-contact step (contact.user_id = sender, so it's verified).
            $table->string('phone', 20)->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            // Set once, atomically, when the greeting is queued: an unknown person is greeted only once.
            $table->timestamp('greeted_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('telegram_accounts');
    }
};
