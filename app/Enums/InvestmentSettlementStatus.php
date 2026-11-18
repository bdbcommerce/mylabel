<?php

namespace App\Enums;

/**
 * A settlement is drafted from the estimate, confirmed by finance (the final after-tax figure) and approved by an
 * admin other than the confirming user (S12b review §2.1). Approved settlements change only through Reopen (G17).
 */
enum InvestmentSettlementStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Approved = 'approved';

    public function label(): string
    {
        return __("crm.status.investment_settlement.{$this->value}");
    }

    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'muted',
            self::Confirmed => 'warn',
            self::Approved => 'ok',
        };
    }
}
