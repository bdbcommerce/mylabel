<?php

namespace App\Jobs;

use App\Enums\TelegramMessageDirection;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Services\Telegram\ConversationRecorder;
use App\Services\Telegram\TelegramBots;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * The one greeting to an unknown person who wrote to the main account (user, 2026-10-21): sent as the main account
 * through the Business connection, in the person's language, with a deep link into the assistant bot. Queued so
 * the webhook answers Telegram at once. The sent message is stored in the conversation (direction out, by bot).
 */
class SendTelegramGreeting implements ShouldQueue
{
    use Queueable;

    /**
     * Deep-link payload marking people who came from the main account's greeting.
     */
    public const START_PAYLOAD = 'main';

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120, 600];

    public function __construct(public int $accountId, public int $conversationId) {}

    public function handle(ConversationRecorder $recorder): void
    {
        $account = TelegramAccount::find($this->accountId);
        $conversation = TelegramConversation::with('businessConnection')->find($this->conversationId);
        $connection = $conversation?->businessConnection;

        if ($account === null || $connection === null || ! $connection->isTrusted() || ! $connection->can_reply) {
            return;
        }

        $locale = $account->preferredLocale();
        $link = TelegramBots::assistantDeepLink(self::START_PAYLOAD);

        try {
            $sent = TelegramBots::assistant()->sendMessage(
                $conversation->chat_id,
                __('telegram.assistant.greeting', ['name' => e($account->first_name ?? ''), 'link' => e($link)], $locale),
                ['inline_keyboard' => [[['text' => __('telegram.assistant.greeting_button', [], $locale), 'url' => $link]]]],
                $connection->connection_id,
            );
        } catch (RequestException $exception) {
            // The person blocked the account or the chat is gone: retrying cannot help.
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('Telegram greeting not delivered.', ['account' => $account->id, 'status' => $exception->response->status()]);

                return;
            }

            throw $exception;
        }

        if ($sent !== null) {
            $recorder->record($conversation, $sent + ['business_connection_id' => $connection->connection_id], TelegramMessageDirection::Out, sentByBot: true);
        }
    }
}
