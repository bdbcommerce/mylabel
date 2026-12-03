<?php

namespace App\Enums;

/**
 * Computed KPI measures (S15a-2; original review §2, addendum §1–§7): reports over existing documents, never ledger
 * rows. Their target, type and information-only period live in config/crm.php kpi.measures. Part 1: sales S2, S4,
 * S5 (information form) and the tender win rate.
 */
enum KpiMeasure: string
{
    case OverdueShare = 'overdue_share';
    case OfferWinRate = 'offer_win_rate';
    case PriceDiscipline = 'price_discipline';
    case TenderWinRate = 'tender_win_rate';

    public function label(): string
    {
        return __("kpi.measure.{$this->value}");
    }

    /**
     * The reviews' short code (S2, S4, S5; the tender win rate has none).
     */
    public function shortCode(): ?string
    {
        return match ($this) {
            self::OverdueShare => 'S2',
            self::OfferWinRate => 'S4',
            self::PriceDiscipline => 'S5',
            self::TenderWinRate => null,
        };
    }
}
