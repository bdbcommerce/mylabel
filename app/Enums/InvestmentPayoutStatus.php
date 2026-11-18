<?php

namespace App\Enums;

/**
 * Lifecycle of an investment payout (S12b review §2.2): requested → approved → paid, or cancelled before it is paid.
 * Paid is set only through the linked 1C outgoing payment (Part B).
 */
enum InvestmentPayoutStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.investment_payout.{$this->value}");
    }

    public function tone(): string
    {
        return match ($this) {
            self::Requested => 'muted',
            self::Approved => 'info',
            self::Paid => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
