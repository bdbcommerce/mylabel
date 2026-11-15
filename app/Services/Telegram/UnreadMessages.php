<?php

namespace App\Services\Telegram;

use App\Enums\TelegramMessageDirection;
use App\Models\TelegramConversation;
use App\Models\TelegramConversationRead;
use App\Models\TelegramMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Unread Telegram messages, per staff user (user, 2026-10-23). A conversation is unread for a user when it has an
 * incoming message above their read marker (telegram_conversation_reads.last_read_message_id, 0 when never opened).
 * Opening a conversation (or the lead page showing it) moves the marker to its newest message.
 */
class UnreadMessages
{
    /**
     * Conversations with unread incoming messages: one pass over telegram_conversations with the user's markers
     * joined (unique index on user + conversation), using the denormalised last_inbound_message_id.
     */
    public function conversationCount(User $user): int
    {
        return TelegramConversation::query()
            ->leftJoin('telegram_conversation_reads as tg_read', function (JoinClause $join) use ($user): void {
                $join->on('tg_read.telegram_conversation_id', '=', 'telegram_conversations.id')
                    ->where('tg_read.user_id', '=', $user->id);
            })
            ->whereNotNull('telegram_conversations.last_inbound_message_id')
            ->whereRaw('telegram_conversations.last_inbound_message_id > coalesce(tg_read.last_read_message_id, 0)')
            ->count();
    }

    /**
     * Add an unread_count column (incoming messages above the user's marker) to a conversation query. The count
     * is a correlated subquery on the (conversation, direction, id) index, evaluated for the listed page only.
     *
     * @param  Builder<TelegramConversation>  $query
     * @return Builder<TelegramConversation>
     */
    public function withUnreadCount(Builder $query, User $user): Builder
    {
        $marker = TelegramConversationRead::query()
            ->select('last_read_message_id')
            ->whereColumn('telegram_conversation_reads.telegram_conversation_id', 'telegram_conversations.id')
            ->where('telegram_conversation_reads.user_id', $user->id)
            ->limit(1);

        $count = TelegramMessage::query()
            ->selectRaw('count(*)')
            ->whereColumn('telegram_messages.telegram_conversation_id', 'telegram_conversations.id')
            ->where('telegram_messages.direction', TelegramMessageDirection::In->value)
            ->whereRaw('telegram_messages.id > coalesce(('.$marker->toSql().'), 0)', $marker->getBindings());

        if ($query->getQuery()->columns === null) {
            $query->select('telegram_conversations.*');
        }

        return $query->selectSub($count, 'unread_count');
    }

    /**
     * Only conversations with unread incoming messages for the user.
     *
     * @param  Builder<TelegramConversation>  $query
     * @return Builder<TelegramConversation>
     */
    public function onlyUnread(Builder $query, User $user): Builder
    {
        return $query->whereNotNull('telegram_conversations.last_inbound_message_id')
            ->whereRaw('telegram_conversations.last_inbound_message_id > coalesce((select r.last_read_message_id from telegram_conversation_reads r where r.telegram_conversation_id = telegram_conversations.id and r.user_id = ?), 0)', [$user->id]);
    }

    /**
     * The user's markers for these conversations (conversation id => last read message id; 0 when never opened).
     *
     * @param  list<int>  $conversationIds
     * @return array<int, int>
     */
    public function markers(User $user, array $conversationIds): array
    {
        $markers = TelegramConversationRead::query()
            ->where('user_id', $user->id)
            ->whereIn('telegram_conversation_id', $conversationIds)
            ->pluck('last_read_message_id', 'telegram_conversation_id')
            ->all();

        return collect($conversationIds)->mapWithKeys(fn (int $id): array => [$id => (int) ($markers[$id] ?? 0)])->all();
    }

    /**
     * Move the user's markers to the newest message of each conversation (never backwards).
     *
     * @param  list<int>  $conversationIds
     */
    public function markRead(User $user, array $conversationIds): void
    {
        $latest = TelegramMessage::query()
            ->whereIn('telegram_conversation_id', $conversationIds)
            ->groupBy('telegram_conversation_id')
            ->pluck(DB::raw('max(id)'), 'telegram_conversation_id');

        foreach ($latest as $conversationId => $messageId) {
            $read = TelegramConversationRead::firstOrNew(['user_id' => $user->id, 'telegram_conversation_id' => (int) $conversationId]);

            if ($read->exists && $read->last_read_message_id >= (int) $messageId) {
                continue;
            }

            try {
                $read->fill(['last_read_message_id' => (int) $messageId, 'read_at' => now()])->save();
            } catch (UniqueConstraintViolationException) {
                // The same user opened it twice at once: the other request stored the marker.
            }
        }
    }
}
