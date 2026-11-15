<?php

namespace App\Services\Documents;

use App\Models\ClientInvoice;

/**
 * "Create invoice" lost a race: the delivery (or the order's services) is already on another active invoice, which
 * the caller links to ("DLV-… is already on INV-…"). Nothing was created.
 */
class DeliveryAlreadyBilled extends TransitionNotAllowed
{
    public function __construct(string $message, public ClientInvoice $invoice)
    {
        parent::__construct($message);
    }
}
