<?php

namespace App\Enums;

/**
 * Where a Telegram conversation/message came in: the company's main account through Telegram Business, or a chat
 * with our assistant bot.
 */
enum TelegramSource: string
{
    case MainProfile = 'main_profile';
    case Bot = 'bot';

    public function label(): string
    {
        return __("telegram.crm.sources.{$this->value}");
    }
}
