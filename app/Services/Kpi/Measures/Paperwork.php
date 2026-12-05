<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;

/**
 * D3 — paperwork complete (original review §2.4): the courier's completed deliveries; a hit = the recipient's name and
 * at least one signed-note photo (attachments of kind signed_delivery_note).
 */
class Paperwork extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::Paperwork;
    }

    public function compute(string $period): array
    {
        $result = [];

        foreach (app(CourierDeliveries::class)->forPeriod($period) as $delivery) {
            $named = filled($delivery->recipient_name);
            $photo = (int) $delivery->photos_count > 0;
            $hit = $named && $photo;
            self::add($result, (int) $delivery->assigned_user_id, CourierDeliveries::item($delivery, $hit ? 'complete' : (! $photo ? 'no_photo' : 'no_recipient')), $hit);
        }

        return self::finish($result);
    }
}
