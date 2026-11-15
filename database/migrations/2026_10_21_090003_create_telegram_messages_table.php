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
         * Every message in a conversation (user, 2026-10-21). Files are never downloaded or stored: only Telegram's
         * file_id / file_unique_id and metadata. Staff fetch a file on demand through the Bot API (getFile, 20 MB).
         */
        Schema::create('telegram_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_conversation_id')->constrained()->cascadeOnDelete();
            // App\Enums\TelegramSource (copied from the conversation) and App\Enums\TelegramMessageDirection.
            $table->string('source', 16);
            $table->string('direction', 8);
            $table->unsignedBigInteger('telegram_message_id');
            $table->string('business_connection_id', 128)->nullable();
            $table->unsignedBigInteger('sender_telegram_id')->nullable();
            $table->string('sender_name')->nullable();
            // Sent by our bot (greeting, bot replies) rather than typed by a person.
            $table->boolean('sent_by_bot')->default(false);
            // App\Enums\TelegramMessageType.
            $table->string('type', 16);
            $table->text('text')->nullable();
            $table->string('file_id')->nullable();
            $table->string('file_unique_id', 128)->nullable();
            $table->string('file_name')->nullable();
            $table->string('mime_type', 128)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            // Type-specific details: duration, width/height, location, shared contact, sticker emoji, ...
            $table->json('meta')->nullable();
            $table->timestamp('sent_at');
            $table->timestamp('edited_at')->nullable();
            // Deleted by the person in Telegram (deleted_business_messages); the row is kept for the record.
            $table->timestamp('deleted_in_telegram_at')->nullable();
            $table->timestamps();

            // Telegram re-delivers an update when the webhook is slow: the second copy updates the first.
            $table->unique(['telegram_conversation_id', 'telegram_message_id'], 'tg_messages_conversation_message_unique');
            $table->index(['telegram_conversation_id', 'sent_at']);
            // Unread counts: incoming messages of a conversation above a message id.
            $table->index(['telegram_conversation_id', 'direction', 'id'], 'tg_messages_conversation_direction_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('telegram_messages');
    }
};
