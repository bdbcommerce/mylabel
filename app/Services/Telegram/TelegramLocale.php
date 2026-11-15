<?php

namespace App\Services\Telegram;

/**
 * Picks the bot language for a Telegram person: their language_code when it is one of the app languages
 * (uz/ru/en, "ru-RU" counts as ru), otherwise Uzbek (user, 2026-10-21).
 */
class TelegramLocale
{
    public static function fromLanguageCode(?string $languageCode): string
    {
        $language = strtolower(substr((string) $languageCode, 0, 2));

        return in_array($language, config('crm.locales'), true) ? $language : 'uz';
    }
}
