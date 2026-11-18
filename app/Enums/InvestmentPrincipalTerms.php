<?php

namespace App\Enums;

/**
 * What happens to the free part of the principal at the end of a period (S12b review §2, §8.5): returned to the
 * investor, or rolled into the renewal. The tied part always moves with the carried goods (N2).
 */
enum InvestmentPrincipalTerms: string
{
    case ReturnAtEnd = 'return_at_end';
    case RollOver = 'roll_over';

    public function label(): string
    {
        return __("investments.principal_terms.{$this->value}");
    }
}
