<?php

namespace App\Enums;

/**
 * Lifecycle status of a supplier invoice.
 */
enum SupplierInvoiceStatus: string
{
    case New = 'new';
    case NeedsReview = 'needs_review';
    case Matched = 'matched';
    case Approved = 'approved';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Rejected = 'rejected';

    public function label(): string
    {
        return __("crm.status.supplier_invoice.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::New => 'muted',
            self::NeedsReview => 'warn',
            self::Matched => 'info',
            self::Approved => 'info',
            self::PartiallyPaid => 'info',
            self::Paid => 'ok',
            self::Rejected => 'bad',
        };
    }
}
