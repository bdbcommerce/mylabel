<?php

namespace App\Services\Telegram;

use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramSource;
use App\Models\TelegramAccount;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;

/**
 * Stores Telegram chats and their messages. Idempotent: Telegram re-delivers an update when the webhook is slow,
 * and the same message (chat + message id) is then left as it is.
 */
class ConversationRecorder
{
    public function conversation(TelegramSource $source, int $chatId, ?TelegramAccount $account, ?TelegramBusinessConnection $connection = null): TelegramConversation
    {
        $conversation = TelegramConversation::createOrFirst(
            ['chat_key' => TelegramConversation::keyFor($source, $chatId, $connection)],
            [
                'source' => $source,
                'chat_id' => $chatId,
                'telegram_business_connection_id' => $connection?->id,
                'telegram_account_id' => $account?->id,
            ],
        );

        if ($account !== null && $conversation->telegram_account_id === null) {
            $conversation->forceFill(['telegram_account_id' => $account->id])->save();
        }

        return $conversation;
    }

    /**
     * Save one message (a re-delivered copy is ignored and the stored row returned).
     *
     * @param  array<string, mixed>  $message  Telegram Message object
     */
    public function record(TelegramConversation $conversation, array $message, TelegramMessageDirection $direction, bool $sentByBot = false): TelegramMessage
    {
        $parsed = MessageParser::parse($message);
        $sentAt = isset($message['date']) ? now()->setTimestamp((int) $message['date']) : now();

        $stored = TelegramMessage::createOrFirst(
            ['telegram_conversation_id' => $conversation->id, 'telegram_message_id' => (int) ($message['message_id'] ?? 0)],
            array_merge($parsed, [
                'source' => $conversation->source,
                'direction' => $direction,
                'business_connection_id' => $message['business_connection_id'] ?? null,
                'sender_telegram_id' => isset($message['from']['id']) ? (int) $message['from']['id'] : null,
                'sender_name' => $this->senderName($message),
                'sent_by_bot' => $sentByBot || isset($message['sender_business_bot']),
                'sent_at' => $sentAt,
            ]),
        );

        if ($stored->wasRecentlyCreated) {
            $conversation->increment('messages_count', 1, [
                'last_message_at' => $conversation->last_message_at?->greaterThan($sentAt) ? $conversation->last_message_at : $sentAt,
            ]);
        }

        return $stored;
    }

    /**
     * An edited message replaces the stored text/file; an edit of a message we never saw is stored as new.
     *
     * @param  array<string, mixed>  $message
     */
    public function recordEdit(TelegramConversation $conversation, array $message, TelegramMessageDirection $direction): TelegramMessage
    {
        $stored = $conversation->messages()->where('telegram_message_id', (int) ($message['message_id'] ?? 0))->first();

        if ($stored === null) {
            $stored = $this->record($conversation, $message, $direction);
        } else {
            $stored->fill(MessageParser::parse($message));
        }

        $stored->edited_at = isset($message['edit_date']) ? now()->setTimestamp((int) $message['edit_date']) : now();
        $stored->save();

        return $stored;
    }

    /**
     * @param  list<int>  $messageIds
     */
    public function markDeleted(TelegramConversation $conversation, array $messageIds): int
    {
        return $conversation->messages()
            ->whereIn('telegram_message_id', array_map('intval', $messageIds))
            ->whereNull('deleted_in_telegram_at')
            ->update(['deleted_in_telegram_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function senderName(array $message): ?string
    {
        $from = $message['from'] ?? null;

        if (! is_array($from)) {
            return null;
        }

        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? ''));

        return mb_substr($name !== '' ? $name : (string) ($from['username'] ?? ''), 0, 255) ?: null;
    }
}
