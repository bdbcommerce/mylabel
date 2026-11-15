<?php

namespace App\Enums;

/**
 * Lifecycle status of a client invoice.
 */
enum ClientInvoiceStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.client_invoice.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'muted',
            self::Issued => 'info',
            self::PartiallyPaid => 'info',
            self::Paid => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
