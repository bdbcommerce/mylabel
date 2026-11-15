<?php

namespace App\Services\Telegram;

/**
 * Which bot does what. One bot by default: the CRM login bot is also the assistant (Business connection, client
 * onboarding, Mini App). With TELEGRAM_ASSISTANT_BOT_TOKEN set, the assistant is a second bot with its own username,
 * webhook (/telegram/assistant/webhook) and secret, and the login bot only links staff accounts.
 */
class TelegramBots
{
    public const MAIN = 'main';

    public const ASSISTANT = 'assistant';

    public static function hasSeparateAssistant(): bool
    {
        return filled(config('services.telegram.assistant.bot_token'));
    }

    public static function assistantToken(): ?string
    {
        return self::hasSeparateAssistant()
            ? config('services.telegram.assistant.bot_token')
            : config('services.telegram.bot_token');
    }

    public static function assistantUsername(): ?string
    {
        return self::hasSeparateAssistant()
            ? config('services.telegram.assistant.bot_username')
            : config('services.telegram.bot_username');
    }

    /**
     * The secret Telegram must echo in X-Telegram-Bot-Api-Secret-Token for a bot's webhook ('' = refuse everything).
     */
    public static function webhookSecret(string $bot): string
    {
        return (string) ($bot === self::ASSISTANT
            ? config('services.telegram.assistant.webhook_secret')
            : config('services.telegram.webhook_secret'));
    }

    /**
     * Does a webhook for $bot receive the assistant's updates (Business, onboarding)?
     */
    public static function handlesAssistant(string $bot): bool
    {
        return $bot === self::ASSISTANT || ! self::hasSeparateAssistant();
    }

    /**
     * Does a webhook for $bot receive staff account linking (/start <CRM link token>)?
     */
    public static function handlesStaffLinking(string $bot): bool
    {
        return $bot === self::MAIN;
    }

    public static function assistant(): BotApi
    {
        return new BotApi(self::assistantToken());
    }

    /**
     * Deep link into the assistant bot, e.g. t.me/<bot>?start=main (the greeting sent from the main account).
     */
    public static function assistantDeepLink(string $payload): string
    {
        return 'https://t.me/'.self::assistantUsername().'?start='.$payload;
    }

    public static function miniAppUrl(): string
    {
        return (string) (config('services.telegram.mini_app_url') ?: url('/mini-app'));
    }

    /**
     * Inline keyboard with one "open the Mini App" Web App button.
     *
     * @return array<string, mixed>
     */
    public static function miniAppKeyboard(string $buttonText): array
    {
        return ['inline_keyboard' => [[['text' => $buttonText, 'web_app' => ['url' => self::miniAppUrl()]]]]];
    }
}
