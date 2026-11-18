<?php

namespace App\Enums;

/**
 * A period settlement (at the agreement's end) or a run-off settlement (every 3 months afterwards, review §8.4).
 */
enum InvestmentSettlementKind: string
{
    case Period = 'period';
    case RunOff = 'run_off';

    public function label(): string
    {
        return __("investments.settlement_kinds.{$this->value}");
    }
}
