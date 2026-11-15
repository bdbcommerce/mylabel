<?php

namespace App\Console\Commands;

use App\Services\Telegram\BotApi;
use App\Services\Telegram\TelegramBots;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:set-webhook {--url= : Public base URL (defaults to APP_URL)} {--bot=main : main (the login bot) or assistant (only with TELEGRAM_ASSISTANT_BOT_TOKEN)}')]
#[Description('Register this app\'s webhook endpoint with a Telegram bot (with the Business update types on the assistant)')]
class TelegramSetWebhook extends Command
{
    /**
     * Update types the assistant needs: its own chats plus the main account's Telegram Business traffic.
     */
    private const ASSISTANT_UPDATES = ['message', 'business_connection', 'business_message', 'edited_business_message', 'deleted_business_messages'];

    public function handle(): int
    {
        $bot = (string) $this->option('bot');

        if (! in_array($bot, [TelegramBots::MAIN, TelegramBots::ASSISTANT], true)) {
            $this->error('--bot must be "main" or "assistant".');

            return self::FAILURE;
        }

        if ($bot === TelegramBots::ASSISTANT && ! TelegramBots::hasSeparateAssistant()) {
            $this->error('No separate assistant bot: set TELEGRAM_ASSISTANT_BOT_TOKEN, or register the main bot (it is the assistant too).');

            return self::FAILURE;
        }

        $secret = TelegramBots::webhookSecret($bot);

        if ($secret === '') {
            $this->error($bot === TelegramBots::ASSISTANT ? 'Set TELEGRAM_ASSISTANT_WEBHOOK_SECRET in .env first.' : 'Set TELEGRAM_WEBHOOK_SECRET in .env first.');

            return self::FAILURE;
        }

        $baseUrl = rtrim($this->option('url') ?: config('app.url'), '/');
        $route = $bot === TelegramBots::ASSISTANT ? 'telegram.assistant.webhook' : 'telegram.webhook';
        $webhookUrl = $baseUrl.route($route, absolute: false);
        $api = $bot === TelegramBots::ASSISTANT ? TelegramBots::assistant() : new BotApi;

        $api->setWebhook($webhookUrl, $secret, TelegramBots::handlesAssistant($bot) ? self::ASSISTANT_UPDATES : ['message']);

        $this->info("Webhook registered: {$webhookUrl}");

        return self::SUCCESS;
    }
}
