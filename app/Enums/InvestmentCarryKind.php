<?php

namespace App\Enums;

/**
 * A carry-over item (S12b review §8.2, §8.3): funded goods not sold by the cut-off, a funded sale not fully paid by
 * the cut-off, or a correction moved into the next settlement (G17).
 */
enum InvestmentCarryKind: string
{
    case Unsold = 'unsold';
    case PendingSale = 'pending_sale';
    case Adjustment = 'adjustment';

    public function label(): string
    {
        return __("investments.carry_kinds.{$this->value}");
    }
}
