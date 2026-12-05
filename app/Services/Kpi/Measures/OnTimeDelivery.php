<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;

/**
 * D1 — on-time completion (original review §2.4): the courier's completed deliveries that had a planned date; a hit =
 * delivered on or before the planned day (Tashkent). Deliveries without a planned date are left out (counted).
 */
class OnTimeDelivery extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::OnTimeDelivery;
    }

    public function compute(string $period): array
    {
        $result = [];

        foreach (app(CourierDeliveries::class)->forPeriod($period) as $delivery) {
            $userId = (int) $delivery->assigned_user_id;

            if ($delivery->planned_at === null) {
                self::exclude($result, $userId, 'no_planned_date');

                continue;
            }

            $hit = self::day($delivery->delivered_at) <= self::day($delivery->planned_at);
            self::add($result, $userId, CourierDeliveries::item($delivery, $hit ? 'on_time' : 'late'), $hit);
        }

        return self::finish($result);
    }
}
