<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Models\KpiEntry;

/**
 * F3 — company overdue share (original review §2.3; addendum §4 keeps ticket invoices in): at the month end (or now),
 * Σ remaining of every overdue client invoice ÷ Σ remaining of every open one (the S2 rebuild, without the manager or
 * ticket filter). A team figure credited to every finance user. Control: DSO = open receivables ÷ (paid revenue of the
 * last 90 days ÷ 90), paid revenue from the KPI ledger's counted rows.
 */
class CompanyOverdue extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::CompanyOverdue;
    }

    public function compute(string $period): array
    {
        $row = self::blank();

        foreach (app(OverdueShare::class)->openAt($period, managedOnly: false) as $open) {
            $row['denominator'] += $open['remaining'];
            $row['count']++;

            if ($open['overdue']) {
                $row['numerator'] += $open['remaining'];
                $row['hits']++;
            }

            $row['items'][] = OverdueShare::item($open);
        }

        if ($row['count'] === 0) {
            return [];
        }

        $asOf = self::asOf($period);
        $revenue = (float) KpiEntry::query()->counted()->where('event_at', '>', $asOf->subDays(90))->where('event_at', '<=', $asOf)->sum('amount');
        $row['control'] = ['dso_days' => $revenue > 0 ? round($row['denominator'] / ($revenue / 90), 1) : null];
        unset($row['values']);

        return $this->team($row);
    }
}
