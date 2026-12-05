<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DeliveryShortReason;
use App\Enums\KpiMeasure;

/**
 * D4 — damage rate (original review §2.4): the courier's completed deliveries; a hit (in the numerator, a ceiling of
 * 1 %) = the short reason "damaged". Refusals for other reasons (the client's choice) are never counted against them.
 */
class DamageRate extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::DamageRate;
    }

    public function compute(string $period): array
    {
        $result = [];

        foreach (app(CourierDeliveries::class)->forPeriod($period) as $delivery) {
            $hit = $delivery->partial_reason_code === DeliveryShortReason::Damaged;
            self::add($result, (int) $delivery->assigned_user_id, CourierDeliveries::item($delivery, $hit ? 'damaged' : 'clean'), $hit);
        }

        return self::finish($result);
    }
}
