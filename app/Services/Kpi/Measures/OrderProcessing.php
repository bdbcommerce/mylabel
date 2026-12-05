<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\OrderStatus;
use App\Models\DocumentStatusHistory;
use App\Models\Order;
use Carbon\CarbonImmutable;

/**
 * O1 — order processing time (original review §2.2): orders accepted this month (their new → accepted status row),
 * credited to the user of that row; a hit = accepted within crm.kpi.measures.order_processing.sla_hours working hours
 * of the order's creation. Time waiting for a credit approval is left out: from orders.credit_approval_requested_at
 * to the accept (the block itself has no recorded start, so the request is the earliest moment the CRM knows).
 */
class OrderProcessing extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::OrderProcessing;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $rows = DocumentStatusHistory::query()->where('documentable_type', (new Order)->getMorphClass())
            ->where('from_status', OrderStatus::New->value)->where('to_status', OrderStatus::Accepted->value)
            ->whereNotNull('user_id')->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->orderBy('id')->get(['documentable_id', 'user_id', 'created_at'])->keyBy('documentable_id');

        if ($rows->isEmpty()) {
            return [];
        }

        $orders = Order::query()->whereKey($rows->keys()->all())->with('company:id,legal_name,short_name')
            ->get(['id', 'number', 'company_id', 'created_at', 'credit_approval_requested_at'])->keyBy('id');
        $sla = $this->slaHours();
        $result = [];

        foreach ($rows as $orderId => $row) {
            $order = $orders->get($orderId);

            if ($order === null) {
                continue;
            }

            $accepted = CarbonImmutable::instance($row->created_at);
            $hours = $this->hours->between($order->created_at, $accepted);
            $requested = $order->credit_approval_requested_at;

            if ($requested !== null && $requested->lt($accepted)) {
                $hours -= $this->hours->between($requested->gt($order->created_at) ? $requested : $order->created_at, $accepted);
            }

            $hours = max(0.0, $hours);
            $hit = $hours <= $sla;
            self::add($result, (int) $row->user_id, [
                'type' => $order->getMorphClass(), 'id' => (string) $order->id, 'number' => $order->number,
                'client' => $order->company?->short_name ?: $order->company?->legal_name,
                'date' => self::day($order->created_at), 'date2' => self::day($accepted),
                'result' => $hit ? 'on_time' : 'late', 'value' => round($hours, 2), 'value_unit' => 'hours', 'waiting_excluded' => $requested !== null,
            ], $hit, value: $hours);
        }

        return self::finish($result);
    }
}
