<?php

namespace App\Enums;

/**
 * Purpose of a company address.
 */
enum AddressType: string
{
    case Legal = 'legal';
    case Billing = 'billing';
    case Delivery = 'delivery';
}
