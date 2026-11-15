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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // Nullable: participants who register through the Telegram assistant bot have no email (staff always do).
            $table->string('email')->nullable()->unique();
            // Digits only. Usually captured from Telegram's own "share contact"; a website request (S4) stores the
            // typed number, so phone_verified_at says whether it was confirmed as the person's own.
            $table->string('phone', 20)->nullable()->unique();
            // Set by Telegram share contact / CRM Telegram linking; null = typed on a website form (unverified).
            $table->timestamp('phone_verified_at')->nullable();
            // Digits only. The work number shown to clients on offers (manager contact); empty = the company
            // phone from Settings. The Telegram-verified phone above is never shown to clients.
            $table->string('work_phone', 20)->nullable();
            // The Telegram user id (equal to the private chat id with the bot), linked by the CRM login flow or the
            // assistant bot's share-contact step. A message from this id is a known person: no lead, no greeting.
            $table->unsignedBigInteger('telegram_chat_id')->nullable()->unique();
            $table->string('telegram_username')->nullable();
            $table->timestamp('telegram_linked_at')->nullable();
            // Interface language (uz/ru/en); null means the app default (APP_LOCALE).
            $table->string('locale', 5)->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();

            // Users → sessions (where user_id order by last_activity) and the guest prune (user_id null, old last_activity).
            $table->index(['user_id', 'last_activity']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
