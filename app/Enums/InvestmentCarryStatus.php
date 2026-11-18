<?php

namespace App\Enums;

/**
 * Where a carry-over item stands (S12b review §2, §8.4, §8.9): open, recognised in a settlement (sold and paid),
 * taken over by the company by agreement with the investor, or written off.
 */
enum InvestmentCarryStatus: string
{
    case Open = 'open';
    case Recognised = 'recognised';
    case TakenOver = 'taken_over';
    case WrittenOff = 'written_off';

    public function label(): string
    {
        return __("investments.carry_statuses.{$this->value}");
    }
}
