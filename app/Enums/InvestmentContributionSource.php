<?php

namespace App\Enums;

/**
 * Where a contribution came from (S12b review §2): an incoming 1C payment linked by finance, or free principal
 * rolled over from the previous agreement of the chain (no payment).
 */
enum InvestmentContributionSource: string
{
    case Payment = 'payment';
    case Rollover = 'rollover';
}
