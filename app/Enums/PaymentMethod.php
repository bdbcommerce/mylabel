<?php

namespace App\Enums;

/**
 * How a payment was made.
 */
enum PaymentMethod: string
{
    case Bank = 'bank';
    case Cash = 'cash';
    case Card = 'card';
}
