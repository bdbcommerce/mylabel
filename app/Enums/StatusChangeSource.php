<?php

namespace App\Enums;

/**
 * Who or what triggered a document status change.
 */
enum StatusChangeSource: string
{
    case User = 'user';
    case System = 'system';
    case OneC = '1c';
    case Telegram = 'telegram';
    case Storefront = 'storefront';
    // A client accepting an offer through its customer link (no login).
    case CustomerLink = 'customer_link';
}
