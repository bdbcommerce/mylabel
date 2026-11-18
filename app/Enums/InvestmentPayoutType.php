<?php

namespace App\Enums;

/**
 * What an investment payout pays (S12b review §2): the investor's profit share, a return of free principal, or a
 * rollover of free principal into the renewal (no cash, no 1C).
 */
enum InvestmentPayoutType: string
{
    case ProfitShare = 'profit_share';
    case PrincipalReturn = 'principal_return';
    case Rollover = 'rollover';

    public function label(): string
    {
        return __("investments.payout_types.{$this->value}");
    }
}
