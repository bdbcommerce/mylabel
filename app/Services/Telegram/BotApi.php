<?php

namespace App\Services\Telegram;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Models\IntegrationLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Thin client for the Telegram Bot API (https://core.telegram.org/bots/api).
 * With no TELEGRAM_BOT_TOKEN set, local dev writes outgoing messages to the
 * log instead of sending them; any other environment refuses to run.
 *
 * Every call is logged to integration_logs (system telegram, outbound) with only the chat/connection ids, never
 * the message text, a secret or the token (it is part of the request URL, which is never logged). Network errors
 * are re-thrown as TelegramApiException with the token redacted.
 */
class BotApi
{
    private const API_URL = 'https://api.telegram.org/bot';

    private const FILE_URL = 'https://api.telegram.org/file/bot';

    /**
     * The Bot API's getFile download limit.
     */
    public const MAX_DOWNLOAD_BYTES = 20 * 1024 * 1024;

    /**
     * Payload keys safe to keep in integration_logs.
     */
    private const LOGGED_KEYS = ['chat_id', 'business_connection_id'];

    public function __construct(private ?string $token = null)
    {
        $this->token ??= config('services.telegram.bot_token');
    }

    /**
     * Send a message; through a Business connection when $businessConnectionId is given (it then appears as sent by
     * the business account). Returns Telegram's Message object, or null in the local dry-run.
     *
     * @param  array<string, mixed>  $replyMarkup
     * @return array<string, mixed>|null
     */
    public function sendMessage(int $chatId, string $text, array $replyMarkup = [], ?string $businessConnectionId = null): ?array
    {
        $payload = array_filter([
            'business_connection_id' => $businessConnectionId,
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => $replyMarkup ?: null,
        ]);

        if (blank($this->token)) {
            $this->failUnlessLocal();

            Log::info('[telegram:dry-run] sendMessage', $payload);

            return null;
        }

        $result = $this->call('sendMessage', $payload)['result'] ?? null;

        return is_array($result) ? $result : null;
    }

    /**
     * Reply to a message in a chat (a group): shown as a reply to $messageId, still sent if that message is gone.
     *
     * @return array<string, mixed>|null
     */
    public function replyTo(int $chatId, int $messageId, string $text): ?array
    {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_parameters' => ['message_id' => $messageId, 'allow_sending_without_reply' => true],
        ];

        if (blank($this->token)) {
            $this->failUnlessLocal();

            Log::info('[telegram:dry-run] sendMessage', $payload);

            return null;
        }

        $result = $this->call('sendMessage', $payload)['result'] ?? null;

        return is_array($result) ? $result : null;
    }

    /**
     * Telegram's BusinessConnection object, or null when Telegram doesn't know the id.
     *
     * @return array<string, mixed>|null
     */
    public function getBusinessConnection(string $businessConnectionId): ?array
    {
        if (blank($this->token)) {
            return null;
        }

        try {
            $result = $this->call('getBusinessConnection', ['business_connection_id' => $businessConnectionId])['result'] ?? null;
        } catch (RequestException) {
            return null;
        }

        return is_array($result) ? $result : null;
    }

    /**
     * Resolve a file_id to Telegram's File object (file_path, file_size).
     *
     * @return array{file_path: string, file_size: int|null}
     *
     * @throws TelegramFileUnavailable when the file is too big for the Bot API or no longer available
     */
    public function getFile(string $fileId): array
    {
        if (blank($this->token)) {
            throw TelegramFileUnavailable::unavailable('No bot token is configured.');
        }

        try {
            $result = $this->call('getFile', ['file_id' => $fileId])['result'] ?? null;
        } catch (RequestException $exception) {
            $description = (string) ($exception->response->json('description') ?? '');

            throw str_contains(strtolower($description), 'too big')
                ? TelegramFileUnavailable::tooBig()
                : TelegramFileUnavailable::unavailable($description);
        }

        if (! is_array($result) || blank($result['file_path'] ?? null)) {
            throw TelegramFileUnavailable::unavailable();
        }

        if (isset($result['file_size']) && (int) $result['file_size'] > self::MAX_DOWNLOAD_BYTES) {
            throw TelegramFileUnavailable::tooBig();
        }

        return ['file_path' => (string) $result['file_path'], 'file_size' => isset($result['file_size']) ? (int) $result['file_size'] : null];
    }

    /**
     * Open a download stream for a file_path from getFile (nothing is written to disk).
     *
     * @throws TelegramFileUnavailable
     */
    public function downloadFile(string $filePath): StreamInterface
    {
        try {
            $response = Http::withOptions(['stream' => true])->timeout(60)->get(self::FILE_URL.$this->token.'/'.ltrim($filePath, '/'));
        } catch (ConnectionException $exception) {
            $this->log('downloadFile', [], null, $this->redact($exception->getMessage()));

            throw new TelegramApiException($this->redact($exception->getMessage()));
        }

        $this->log('downloadFile', [], $response);

        if ($response->failed()) {
            throw TelegramFileUnavailable::unavailable();
        }

        return $response->toPsrResponse()->getBody();
    }

    /**
     * @param  list<string>  $allowedUpdates
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, string $secretToken, array $allowedUpdates = ['message']): array
    {
        if (blank($this->token)) {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not set.');
        }

        return $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $method, array $payload): array
    {
        try {
            $response = Http::asJson()
                ->timeout(10)
                ->post(self::API_URL.$this->token.'/'.$method, $payload);
        } catch (ConnectionException $exception) {
            $this->log($method, $payload, null, $this->redact($exception->getMessage()));

            throw new TelegramApiException($this->redact($exception->getMessage()));
        }

        $this->log($method, $payload, $response);

        return (array) $response->throw()->json();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function log(string $method, array $payload, ?Response $response, ?string $error = null): void
    {
        $failed = $response === null || $response->failed();

        IntegrationLog::create([
            'system' => IntegrationSystem::Telegram,
            'direction' => IntegrationDirection::Outbound,
            'operation' => "bot.{$method}",
            'status' => $failed ? IntegrationLogStatus::Failed : IntegrationLogStatus::Success,
            'attempts' => 1,
            'http_status' => $response?->status(),
            'request' => Arr::only($payload, self::LOGGED_KEYS),
            'error' => $error ?? ($failed ? mb_substr((string) $response?->json('description'), 0, 500) : null),
        ]);
    }

    private function redact(string $text): string
    {
        return filled($this->token) ? str_replace((string) $this->token, '***', $text) : $text;
    }

    private function failUnlessLocal(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not set.');
        }
    }
}
