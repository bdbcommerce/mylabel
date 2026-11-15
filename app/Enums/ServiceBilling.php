<?php

namespace App\Enums;

/**
 * Who pays for a service ticket.
 */
enum ServiceBilling: string
{
    case Warranty = 'warranty';
    case Paid = 'paid';
    case Contract = 'contract';
    case Internal = 'internal';
}
