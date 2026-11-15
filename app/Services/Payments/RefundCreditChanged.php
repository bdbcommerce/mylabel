<?php

namespace App\Services\Payments;

use App\Services\Documents\TransitionNotAllowed;

/**
 * Creating a refund: the company's credit changed after the dialog opened (an allocation or another refund), so the
 * amount no longer fits. Nothing was created; $credit is the credit now (spec §3.8 "Qoldiq oʻzgardi").
 */
class RefundCreditChanged extends TransitionNotAllowed
{
    public function __construct(string $message, public float $credit)
    {
        parent::__construct($message);
    }
}
