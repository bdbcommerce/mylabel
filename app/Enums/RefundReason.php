<?php

namespace App\Enums;

/**
 * Why money goes back to a client (S11 design Q7): a fixed list plus "other" with a required text.
 */
enum RefundReason: string
{
    case Overpayment = 'overpayment';
    case InvoiceCancelled = 'invoice_cancelled';
    case OrderCancelled = 'order_cancelled';
    case Other = 'other';

    public function label(): string
    {
        return __("crm.refund_reasons.{$this->value}");
    }
}
