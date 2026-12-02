<?php

namespace App\Enums;

/**
 * Why a KPI ledger row landed in its month (S15a Part A review §3.1 M1–M7):
 *  - bank_date: the latest bank date of the paying payments, month open (M1);
 *  - issue_date: the latest invoice issue date was later than the bank date (prepayment, M3 / D3);
 *  - event_month: the basis date was after the event day (M4), or there was no bank date;
 *  - month_closed: the basis month (or the event month) was closed, so the next open month (M1, M6);
 *  - plus_month: a minus netted into the month of the streak's latest plus while that month is open (M5);
 *  - before_start: an opening row, the basis month is before the KPI start month (§5.3).
 */
enum KpiPeriodReason: string
{
    case BankDate = 'bank_date';
    case IssueDate = 'issue_date';
    case EventMonth = 'event_month';
    case MonthClosed = 'month_closed';
    case PlusMonth = 'plus_month';
    case BeforeStart = 'before_start';

    public function label(): string
    {
        return __("kpi.reason.{$this->value}");
    }
}
