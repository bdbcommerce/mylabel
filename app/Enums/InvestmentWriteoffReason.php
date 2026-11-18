<?php

namespace App\Enums;

/**
 * Why a carry-over item is written off (S12b review §2, §8.9); "other" needs a text.
 */
enum InvestmentWriteoffReason: string
{
    case DeadStock = 'dead_stock';
    case BadDebt = 'bad_debt';
    case Damaged = 'damaged';
    case AgreedTakeover = 'agreed_takeover';
    case Other = 'other';

    public function label(): string
    {
        return __("investments.writeoff_reasons.{$this->value}");
    }
}
