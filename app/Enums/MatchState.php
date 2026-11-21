<?php

namespace App\Enums;

/**
 * Match result of a supplier invoice line against its PO line and received-not-invoiced qty (S13 review §4). The
 * worst issue wins; price_below passes (U6: cheaper than the PO is a note, not a mismatch).
 */
enum MatchState: string
{
    case Unmatched = 'unmatched';
    case Matched = 'matched';
    case PriceBelow = 'price_below';
    case QtyMismatch = 'qty_mismatch';
    case PriceMismatch = 'price_mismatch';
    case VatMismatch = 'vat_mismatch';
    case ExpenseMismatch = 'expense_mismatch';

    /**
     * Whether the line passes the match (a cheaper price included).
     */
    public function passes(): bool
    {
        return $this === self::Matched || $this === self::PriceBelow;
    }

    public function label(): string
    {
        return __("supplier_invoices.match_state.{$this->value}");
    }
}
