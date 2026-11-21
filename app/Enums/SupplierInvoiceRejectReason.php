<?php

namespace App\Enums;

/**
 * Why a supplier invoice was rejected (S13 review §3); "other" needs a text.
 */
enum SupplierInvoiceRejectReason: string
{
    case Duplicate = 'duplicate';
    case NotAnInvoice = 'not_an_invoice';
    case WrongSupplier = 'wrong_supplier';
    case NotOrdered = 'not_ordered';
    case Price = 'price';
    case Other = 'other';

    public function label(): string
    {
        return __("supplier_invoices.reject_reasons.{$this->value}");
    }
}
