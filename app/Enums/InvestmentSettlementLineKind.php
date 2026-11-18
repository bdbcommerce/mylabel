<?php

namespace App\Enums;

/**
 * One audit line of a settlement (S12b review §2): a recognised funded sale, a write-off cost, a recovered bad debt
 * (§8.9) or a correction (G17).
 */
enum InvestmentSettlementLineKind: string
{
    case Sale = 'sale';
    case Writeoff = 'writeoff';
    case Recovery = 'recovery';
    case Adjustment = 'adjustment';

    public function label(): string
    {
        return __("investments.line_kinds.{$this->value}");
    }
}
