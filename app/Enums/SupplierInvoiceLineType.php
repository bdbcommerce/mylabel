<?php

namespace App\Enums;

/**
 * A supplier invoice line: goods (matched to a PO line) or an expense the goods supplier bills (freight, customs …),
 * matched to an approved receipt expense (S13 review §4).
 */
enum SupplierInvoiceLineType: string
{
    case Goods = 'goods';
    case Expense = 'expense';

    public function label(): string
    {
        return __("supplier_invoices.line_type.{$this->value}");
    }
}
