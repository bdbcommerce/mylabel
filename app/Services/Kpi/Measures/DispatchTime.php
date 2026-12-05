<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\OrderStatus;
use App\Models\Delivery;
use App\Models\DocumentStatusHistory;
use App\Models\Order;
use App\Models\OrderItem;

/**
 * O2 — delivery dispatch time (original review §2.2): orders whose first delivery was created this month, credited
 * to that delivery's creator; a hit = created within crm.kpi.measures.dispatch_time.sla_hours working hours of the
 * order's accept (its new → accepted row). Orders with a backorder line are left out (counted as excluded): their wait
 * is for stock, not for the operator. An order with no delivery yet has nobody to credit and is not listed.
 */
class DispatchTime extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::DispatchTime;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $first = Delivery::query()->selectRaw('order_id, min(created_at) as first_at')->groupBy('order_id')
            ->havingRaw('min(created_at) >= ? and min(created_at) < ?', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->pluck('first_at', 'order_id');

        if ($first->isEmpty()) {
            return [];
        }

        $deliveries = Delivery::query()->whereIn('order_id', $first->keys()->all())->orderBy('created_at')->orderBy('id')
            ->get(['id', 'number', 'order_id', 'created_by', 'created_at'])->unique('order_id')->keyBy('order_id');
        $accepted = DocumentStatusHistory::query()->where('documentable_type', (new Order)->getMorphClass())
            ->whereIn('documentable_id', $first->keys()->all())->where('to_status', OrderStatus::Accepted->value)
            ->where('from_status', OrderStatus::New->value)->orderBy('id')->get(['documentable_id', 'created_at'])->keyBy('documentable_id');
        $backorder = OrderItem::query()->whereIn('order_id', $first->keys()->all())->where('is_backorder', true)->distinct()->pluck('order_id')->flip();
        $orders = Order::query()->whereKey($first->keys()->all())->with('company:id,legal_name,short_name')->get(['id', 'number', 'company_id'])->keyBy('id');
        $sla = $this->slaHours();
        $result = [];

        foreach ($deliveries as $orderId => $delivery) {
            $order = $orders->get($orderId);
            $accept = $accepted->get($orderId);

            if ($order === null || $accept === null || $delivery->created_by === null) {
                continue;
            }

            if (isset($backorder[$orderId])) {
                self::exclude($result, (int) $delivery->created_by, 'backorder');

                continue;
            }

            $hours = $this->hours->between($accept->created_at, $delivery->created_at);
            $hit = $hours <= $sla;
            self::add($result, (int) $delivery->created_by, [
                'type' => $order->getMorphClass(), 'id' => (string) $order->id, 'number' => $order->number.' → '.$delivery->number,
                'client' => $order->company?->short_name ?: $order->company?->legal_name,
                'date' => self::day($accept->created_at), 'date2' => self::day($delivery->created_at),
                'result' => $hit ? 'on_time' : 'late', 'value' => round($hours, 2), 'value_unit' => 'hours',
            ], $hit, value: $hours);
        }

        return self::finish($result);
    }
}
