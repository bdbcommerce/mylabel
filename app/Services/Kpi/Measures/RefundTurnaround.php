<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\RefundStatus;
use App\Models\Refund;

/**
 * F4 — refund turnaround (original review §2.3): refunds paid this month (their 1C payment, refunds.paid_at), credited
 * to the finance user who requested them (refunds.created_by); the value = working days from the request to the
 * payment; the figure = their median (≤ 3); an item is a hit when it took at most the target.
 */
class RefundTurnaround extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::RefundTurnaround;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $target = (float) config('crm.kpi.measures.refund_turnaround.target', 3);
        $result = [];

        Refund::query()->where('status', RefundStatus::Paid)->whereNotNull('created_by')
            ->where('paid_at', '>=', $from)->where('paid_at', '<', $to)
            ->with('company:id,legal_name,short_name')->get(['id', 'number', 'company_id', 'created_by', 'created_at', 'paid_at', 'amount'])
            ->each(function (Refund $refund) use (&$result, $target): void {
                $days = $this->hours->daysBetween($refund->created_at, $refund->paid_at);
                $hit = $days <= $target;
                self::add($result, (int) $refund->created_by, [
                    'type' => $refund->getMorphClass(), 'id' => (string) $refund->id, 'number' => $refund->number,
                    'client' => $refund->company?->short_name ?: $refund->company?->legal_name,
                    'date' => self::day($refund->created_at), 'date2' => self::day($refund->paid_at),
                    'result' => $hit ? 'on_time' : 'late', 'value' => round($days, 2), 'value_unit' => 'days',
                ], $hit, value: $days);
            });

        return self::finish($result);
    }
}
