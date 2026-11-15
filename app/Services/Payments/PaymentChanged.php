<?php

namespace App\Services\Payments;

use App\Services\Documents\TransitionNotAllowed;

/**
 * Allocating: the payment or an invoice changed after the dialog was computed (another allocation, a 1C import).
 * Nothing was written; $preview holds the fresh numbers to confirm again.
 */
class PaymentChanged extends TransitionNotAllowed
{
    /**
     * @param  array<string, mixed>  $preview  PaymentAllocations::preview()
     */
    public function __construct(string $message, public array $preview)
    {
        parent::__construct($message);
    }
}
