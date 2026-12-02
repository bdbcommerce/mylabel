<?php

namespace App\Enums;

/**
 * Kind of a KPI ledger row (S15a Part A review §2, §5.3):
 *  - fully_paid: the first plus of a streak (the source became fully paid);
 *  - repaid: a later plus in the same streak (money came back after a part reversal, D1);
 *  - reversal: a minus (money left a counted source), always to the streak's user;
 *  - opening: a go-live backfill row (bank date before the KPI start month), plus or minus, excluded from every total.
 */
enum KpiEntryKind: string
{
    case FullyPaid = 'fully_paid';
    case Repaid = 'repaid';
    case Reversal = 'reversal';
    case Opening = 'opening';

    public function label(): string
    {
        return __("kpi.kind.{$this->value}");
    }
}
