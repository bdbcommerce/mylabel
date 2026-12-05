<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DeliveryShortReason;
use App\Enums\KpiMeasure;
use App\Models\Delivery;
use Illuminate\Database\Eloquent\Builder;

/**
 * O3 — delivery accuracy (original review §2.2): deliveries completed this month (delivered_at), credited to their
 * creator; a hit = no short reason "wrong item" or "missing from shipment" (damage and the client's choice are not the
 * operator's doing).
 */
class DeliveryAccuracy extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::DeliveryAccuracy;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $result = [];
        $misses = [DeliveryShortReason::WrongItem->value, DeliveryShortReason::MissingFromShipment->value];

        Delivery::query()->tap(fn (Builder $query) => $query->completed())->whereNotNull('created_by')
            ->where('delivered_at', '>=', $from)->where('delivered_at', '<', $to)
            ->with('company:id,legal_name,short_name')
            ->get(['id', 'number', 'company_id', 'created_by', 'delivered_at', 'partial_reason_code'])
            ->each(function (Delivery $delivery) use (&$result, $misses): void {
                $code = $delivery->partial_reason_code instanceof \BackedEnum ? $delivery->partial_reason_code->value : $delivery->partial_reason_code;
                $hit = ! in_array($code, $misses, true);
                self::add($result, (int) $delivery->created_by, [
                    'type' => $delivery->getMorphClass(), 'id' => (string) $delivery->id, 'number' => $delivery->number,
                    'client' => $delivery->company?->short_name ?: $delivery->company?->legal_name,
                    'date' => self::day($delivery->delivered_at), 'date2' => null,
                    'result' => $hit ? 'clean' : (string) $code, 'value' => null,
                ], $hit);
            });

        return $result;
    }
}
