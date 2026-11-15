<?php

namespace App\Enums;

/**
 * State of a company_user link. Pending: registered through the Telegram Mini App and waiting for approval; only
 * active links count as the company's contacts.
 */
enum ContactStatus: string
{
    case Active = 'active';
    case Pending = 'pending';
}
