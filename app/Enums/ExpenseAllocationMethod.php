<?php

namespace App\Enums;

/**
 * How a receipt expense is split over the accepted lines (S12 Q16, addendum §3): by net value (default), by accepted
 * qty, by weight (refused when a product has no weight) or by hand (typed incl.-VAT shares that add up exactly).
 */
enum ExpenseAllocationMethod: string
{
    case Value = 'value';
    case Qty = 'qty';
    case Weight = 'weight';
    case Manual = 'manual';

    public function label(): string
    {
        return __("goods_receipts.allocation_methods.{$this->value}");
    }
}
