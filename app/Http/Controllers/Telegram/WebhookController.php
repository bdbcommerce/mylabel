<?php

namespace App\Http\Controllers\Telegram;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Http\Controllers\Controller;
use App\Models\IntegrationLog;
use App\Services\Telegram\TelegramBots;
use App\Services\Telegram\UpdateHandler;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class WebhookController extends Controller
{
    /**
     * Receive a bot update. Telegram echoes the secret we registered with setWebhook in a header; anything without
     * it is rejected. $bot is "main" (POST /telegram/webhook) or "assistant" (POST /telegram/assistant/webhook, only
     * when a separate assistant bot is configured).
     *
     * Every update is logged to integration_logs (summary only: ids and type, never the text) under the key
     * telegram:{bot}:{update_id}, which also makes re-deliveries idempotent: an update already handled is
     * acknowledged without running again; one that failed runs again.
     */
    public function __invoke(Request $request, UpdateHandler $handler, string $bot = TelegramBots::MAIN): JsonResponse
    {
        $secret = TelegramBots::webhookSecret($bot);

        abort_if(
            $secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')),
            403
        );

        abort_if($bot === TelegramBots::ASSISTANT && ! TelegramBots::hasSeparateAssistant(), 404);

        $update = $request->all();
        $log = $this->claim($bot, $update);

        if ($log === null) {
            return response()->json(['ok' => true]);
        }

        try {
            $handler->handle($update, $bot);
        } catch (Throwable $exception) {
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => mb_substr($exception::class.': '.$exception->getMessage(), 0, 1000), 'finished_at' => now()]);

            throw $exception;
        }

        $log->update(['status' => IntegrationLogStatus::Success, 'finished_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /**
     * Log the update, or return null when it was already handled (Telegram re-delivered it).
     *
     * @param  array<string, mixed>  $update
     */
    private function claim(string $bot, array $update): ?IntegrationLog
    {
        $key = isset($update['update_id']) ? "telegram:{$bot}:".(int) $update['update_id'] : null;
        $type = UpdateHandler::typeOf($update);
        $payload = is_array($update[$type] ?? null) ? $update[$type] : [];

        try {
            return IntegrationLog::create([
                'system' => IntegrationSystem::Telegram,
                'direction' => IntegrationDirection::Inbound,
                'operation' => "webhook.{$type}",
                'idempotency_key' => $key,
                'status' => IntegrationLogStatus::Pending,
                'attempts' => 1,
                'started_at' => now(),
                'request' => array_filter([
                    'bot' => $bot,
                    'update_id' => $update['update_id'] ?? null,
                    'chat_id' => $payload['chat']['id'] ?? null,
                    'from_id' => $payload['from']['id'] ?? ($payload['user']['id'] ?? null),
                    'message_id' => $payload['message_id'] ?? null,
                    'business_connection_id' => $payload['business_connection_id'] ?? ($type === 'business_connection' ? ($payload['id'] ?? null) : null),
                ], fn (mixed $value): bool => $value !== null),
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = IntegrationLog::where('idempotency_key', $key)->first();

            if ($existing === null || $existing->status !== IntegrationLogStatus::Failed) {
                return null;
            }

            $existing->increment('attempts', 1, ['status' => IntegrationLogStatus::Retrying, 'error' => null]);

            return $existing;
        }
    }
}
