<?php

namespace App\Services\Telegram;

use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\StatusChangeSource;
use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramSource;
use App\Jobs\SendTelegramGreeting;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramConversation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Telegram Business updates for the company's main account (user, 2026-10-21):
 *
 * - business_connection: the main account connected, changed or disconnected the bot; stored.
 * - business_message / edited_business_message: every message in the main account's private chats is saved, in
 *   (from the person) or out (staff typing on the main account, or our bot on its behalf).
 * - deleted_business_messages: the stored messages are flagged, not removed.
 *
 * A first message from an unknown person (no CRM user linked to their Telegram id) creates a lead and queues one
 * greeting, sent as the main account, with a deep link into the assistant bot. Known people get no reply.
 * Messages through an unknown, untrusted or disabled connection are ignored.
 */
class BusinessUpdateHandler
{
    public function __construct(private ConversationRecorder $recorder) {}

    /**
     * @param  array<string, mixed>  $connection  Telegram BusinessConnection object
     */
    public function handleConnection(array $connection): ?TelegramBusinessConnection
    {
        if (! isset($connection['id'], $connection['user']['id'])) {
            return null;
        }

        $stored = TelegramBusinessConnection::updateOrCreate(['connection_id' => (string) $connection['id']], [
            'telegram_user_id' => (int) $connection['user']['id'],
            'user_chat_id' => isset($connection['user_chat_id']) ? (int) $connection['user_chat_id'] : null,
            'owner_name' => trim(($connection['user']['first_name'] ?? '').' '.($connection['user']['last_name'] ?? '')) ?: null,
            'owner_username' => $connection['user']['username'] ?? null,
            // Bot API 9.0 moved can_reply into "rights"; older payloads have the top-level flag.
            'can_reply' => (bool) ($connection['rights']['can_reply'] ?? $connection['can_reply'] ?? false),
            'is_enabled' => (bool) ($connection['is_enabled'] ?? true),
            'rights' => $connection['rights'] ?? null,
            'connected_at' => isset($connection['date']) ? now()->setTimestamp((int) $connection['date']) : now(),
        ]);

        if (! $stored->isTrusted()) {
            Log::warning('Telegram Business connection from an account not in TELEGRAM_BUSINESS_ACCOUNT_IDS: its messages are ignored.', [
                'connection' => $stored->id,
                'owner_telegram_id' => $stored->telegram_user_id,
            ]);
        }

        return $stored;
    }

    /**
     * @param  array<string, mixed>  $message  Telegram Message object with business_connection_id
     */
    public function handleMessage(array $message, bool $isEdit = false): void
    {
        $connection = $this->trustedConnection($message['business_connection_id'] ?? null);

        if ($connection === null || ($message['chat']['type'] ?? 'private') !== 'private' || ! isset($message['chat']['id'])) {
            return;
        }

        $isOutgoing = isset($message['sender_business_bot'])
            || (int) ($message['from']['id'] ?? 0) === $connection->telegram_user_id;
        $direction = $isOutgoing ? TelegramMessageDirection::Out : TelegramMessageDirection::In;

        // The other person: the sender of an incoming message; for an outgoing one, the private chat itself.
        $account = TelegramAccount::remember($isOutgoing ? $this->personFromChat($message['chat']) : $message['from']);
        $conversation = $this->recorder->conversation(TelegramSource::MainProfile, (int) $message['chat']['id'], $account, $connection);

        if ($isEdit) {
            $this->recorder->recordEdit($conversation, $message, $direction);

            return;
        }

        $this->recorder->record($conversation, $message, $direction);

        if (! $isOutgoing && ! $account->is_bot) {
            $this->recognise($account, $connection, $conversation);
        }
    }

    /**
     * @param  array<string, mixed>  $deleted  Telegram BusinessMessagesDeleted object
     */
    public function handleDeleted(array $deleted): void
    {
        $connection = $this->trustedConnection($deleted['business_connection_id'] ?? null);

        if ($connection === null || ! isset($deleted['chat']['id'])) {
            return;
        }

        $conversation = TelegramConversation::where('chat_key', TelegramConversation::keyFor(TelegramSource::MainProfile, (int) $deleted['chat']['id'], $connection))->first();

        if ($conversation !== null) {
            $this->recorder->markDeleted($conversation, (array) ($deleted['message_ids'] ?? []));
        }
    }

    /**
     * Known person (a CRM user has this Telegram id): just link and stay silent. Unknown: a lead on the first
     * message, and one greeting ever.
     */
    private function recognise(TelegramAccount $account, TelegramBusinessConnection $connection, TelegramConversation $conversation): void
    {
        if ($account->user_id === null) {
            $knownUserId = User::where('telegram_chat_id', $account->telegram_user_id)->value('id');

            if ($knownUserId !== null) {
                $account->forceFill(['user_id' => $knownUserId])->save();
            }
        }

        if ($account->user_id !== null) {
            return;
        }

        $this->ensureLead($account);

        if (! $connection->can_reply) {
            Log::info('Telegram Business connection cannot reply: greeting skipped.', ['connection' => $connection->id]);

            return;
        }

        // Atomic: only the update that flips greeted_at from null greets, also under concurrent deliveries.
        $claimed = TelegramAccount::whereKey($account->id)->whereNull('greeted_at')->update(['greeted_at' => now()]);

        if ($claimed === 1) {
            SendTelegramGreeting::dispatch($account->id, $conversation->id)->afterCommit();
        }
    }

    private function ensureLead(TelegramAccount $account): void
    {
        if ($account->lead_id !== null) {
            return;
        }

        DB::transaction(function () use ($account): void {
            $locked = TelegramAccount::whereKey($account->id)->lockForUpdate()->first();

            if ($locked === null || $locked->lead_id !== null) {
                return;
            }

            $lead = Lead::create([
                'name' => mb_substr($locked->displayName(), 0, 255),
                'source' => LeadSource::TelegramMainProfile,
                'status' => LeadStatus::New,
                'notes' => trim(__('telegram.crm.lead_note', [
                    'username' => $locked->username !== null ? '@'.$locked->username : '—',
                    'id' => $locked->telegram_user_id,
                ], config('crm.default_locale'))),
            ]);
            $lead->statusHistory()->create([
                'to_status' => LeadStatus::New->value,
                'source' => StatusChangeSource::Telegram,
            ]);

            $locked->forceFill(['lead_id' => $lead->id])->save();
            $account->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * The stored, trusted connection for an id. An id we have never seen is fetched once from Telegram (the
     * business_connection update may have been missed); unknown ids are remembered briefly so they cost nothing.
     */
    private function trustedConnection(mixed $connectionId): ?TelegramBusinessConnection
    {
        if (! is_string($connectionId) || $connectionId === '') {
            return null;
        }

        $connection = TelegramBusinessConnection::where('connection_id', $connectionId)->first();

        if ($connection === null && Cache::add('telegram-business-lookup:'.sha1($connectionId), true, now()->addMinutes(10))) {
            $remote = TelegramBots::assistant()->getBusinessConnection($connectionId);
            $connection = $remote !== null ? $this->handleConnection($remote) : null;
        }

        if ($connection === null || ! $connection->isTrusted()) {
            Log::info('Telegram Business update ignored: unknown or untrusted connection.');

            return null;
        }

        return $connection;
    }

    /**
     * @param  array<string, mixed>  $chat
     * @return array<string, mixed>
     */
    private function personFromChat(array $chat): array
    {
        return array_filter([
            'id' => $chat['id'],
            'first_name' => $chat['first_name'] ?? null,
            'last_name' => $chat['last_name'] ?? null,
            'username' => $chat['username'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
