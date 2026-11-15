<?php

namespace App\Enums;

/**
 * How a website visitor wants to be contacted about their request (S4).
 */
enum ContactPreference: string
{
    case Phone = 'phone';
    case Telegram = 'telegram';

    public function label(?string $locale = null): string
    {
        return __("website.contact_preference.{$this->value}", [], $locale);
    }
}
