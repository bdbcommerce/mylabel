<?php

namespace App\Enums;

/**
 * The three Telegram notices to a ticket's contact (Q10): received (or visit booked), estimate waiting, ready.
 */
enum ServiceNotice: string
{
    case Received = 'received';
    case Estimate = 'estimate';
    case Ready = 'ready';
}
