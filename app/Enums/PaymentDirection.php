<?php

namespace App\Enums;

/**
 * Money in (from a client) or out (to a supplier).
 */
enum PaymentDirection: string
{
    case Incoming = 'incoming';
    case Outgoing = 'outgoing';
}
