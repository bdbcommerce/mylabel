<?php

namespace App\Enums;

/**
 * Kind of a stored Telegram message (user, 2026-10-21). Anything not listed (polls, video notes, animations, ...)
 * is "other"; its file id is still kept when it has one.
 */
enum TelegramMessageType: string
{
    case Text = 'text';
    case Photo = 'photo';
    case Document = 'document';
    case Voice = 'voice';
    case Video = 'video';
    case Audio = 'audio';
    case Sticker = 'sticker';
    case Location = 'location';
    case Contact = 'contact';
    case Other = 'other';

    public function label(): string
    {
        return __("telegram.crm.message_types.{$this->value}");
    }
}
