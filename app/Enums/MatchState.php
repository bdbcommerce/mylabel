<?php

namespace App\Enums;

/**
 * Three-way match result of a supplier invoice line against the PO and goods receipt.
 */
enum MatchState: string
{
    case Unmatched = 'unmatched';
    case Matched = 'matched';
    case QtyMismatch = 'qty_mismatch';
    case PriceMismatch = 'price_mismatch';
}
