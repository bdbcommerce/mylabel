<?php

namespace App\Enums;

/**
 * One check of a supplier invoice (S13 review §4–§5, user "auto path" 2026-11-20). SupplierInvoiceMatcher::checks()
 * returns the failed ones as {code, …params}; the same list is stored as review_reasons and explains on screen why an
 * invoice wasn't approved automatically.
 *
 *  - blocking(): nobody can approve while it fails (fix the data, or reject);
 *  - exception(): a line or bank mismatch — only "Approve anyway" (admin, reason) gets past it (U3);
 *  - the rest stop only the automatic approval (a person confirms, U9).
 */
enum SupplierInvoiceCheck: string
{
    // Header / data checks.
    case ParseFailed = 'parse_failed';
    case NotInvoice = 'not_invoice';
    // Queued or being read from its file: nothing (automatic or a person) approves it until the reading ends.
    case BeingRead = 'being_read';
    // The reader marked a value it couldn't read for sure: a person confirms (never automatic, nothing blocked).
    case UnsureRead = 'unsure_read';
    case UnknownSupplier = 'unknown_supplier';
    case SupplierNotSupplier = 'supplier_not_supplier';
    case MissingNumber = 'missing_number';
    case MissingDate = 'missing_date';
    case NoLines = 'no_lines';
    case ForeignCurrency = 'foreign_currency';
    case Duplicate = 'duplicate';
    case TotalsMismatch = 'totals_mismatch';
    case ProductUnlinked = 'product_unlinked';
    case LineUnlinked = 'line_unlinked';
    case ProductUnknown = 'product_unknown';
    case WrongSupplierPo = 'wrong_supplier_po';
    case PoNotOpen = 'po_not_open';
    case Prepayment = 'prepayment';
    case BankMissing = 'bank_missing';
    // A person changed a value read from the document (user, 2026-11-20): never automatic, finance approves.
    case EditedByPerson = 'edited_by_person';
    // More than the tolerance cheaper than the PO: never automatic, finance may approve normally.
    case PriceFarBelow = 'price_far_below';
    // Exceptions (U3: admin "Approve anyway").
    case QtyOverReceived = 'qty_over_received';
    case QtyOverOrdered = 'qty_over_ordered';
    case PriceAbove = 'price_above';
    case VatRate = 'vat_rate';
    case VatAmount = 'vat_amount';
    case ExpenseUnmatched = 'expense_unmatched';
    case BankMismatch = 'bank_mismatch';

    public function blocking(): bool
    {
        return in_array($this, [
            self::NotInvoice, self::BeingRead, self::UnknownSupplier, self::SupplierNotSupplier, self::MissingNumber, self::MissingDate, self::NoLines,
            self::ForeignCurrency, self::Duplicate, self::TotalsMismatch, self::ProductUnlinked, self::LineUnlinked, self::WrongSupplierPo,
            self::PoNotOpen,
        ], true);
    }

    public function exception(): bool
    {
        return in_array($this, [
            self::QtyOverReceived, self::QtyOverOrdered, self::PriceAbove, self::VatRate, self::VatAmount,
            self::ExpenseUnmatched, self::BankMismatch,
        ], true);
    }

    /**
     * Checks that only send a clean invoice to finance instead of approving it automatically.
     */
    public function waitsForFinance(): bool
    {
        return $this === self::EditedByPerson || $this === self::PriceFarBelow;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function message(array $params = []): string
    {
        return __("supplier_invoices.checks.{$this->value}", array_map(fn ($value): string => is_scalar($value) ? (string) $value : '', $params));
    }
}
