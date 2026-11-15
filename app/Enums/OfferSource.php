<?php

namespace App\Enums;

/**
 * Where an offer was created. Website = a storefront Quote List request (S4, user 2026-10-31), always a draft.
 */
enum OfferSource: string
{
    case Crm = 'crm';
    case Website = 'website';
    case Telegram = 'telegram';
}
