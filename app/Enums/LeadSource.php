<?php

namespace App\Enums;

/**
 * Channel a lead came in through.
 */
enum LeadSource: string
{
    case Site = 'site';
    case Telegram = 'telegram';
    // An unknown person's first message to the company's main Telegram account (Telegram Business), user 2026-10-21.
    case TelegramMainProfile = 'telegram_main_profile';
    case Phone = 'phone';
    case Email = 'email';
    case Tender = 'tender';
    case Referral = 'referral';
    case Other = 'other';

    public function label(): string
    {
        return __("leads.sources.{$this->value}");
    }
}
