<?php

namespace App\Enums;

/**
 * Parsing progress of a supplier invoice (a flag beside the status, S13 review §3); null = never parsed (manual entry).
 */
enum SupplierInvoiceParseState: string
{
    case Queued = 'queued';
    case Parsing = 'parsing';
    case Parsed = 'parsed';
    case Failed = 'failed';

    public function label(): string
    {
        return __("supplier_invoices.parse_state.{$this->value}");
    }
}
