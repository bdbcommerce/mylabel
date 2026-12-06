<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\OrderStatus;
use App\Models\DocumentStatusHistory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PurchaseOrderItem;
use Illuminate\Database\Eloquent\Builder;

/**
 * P1 — backorder cover time (original review §2.6): backorder lines (order_items.is_backorder) of accepted orders that a
 * purchase order line covers (purchase_order_items.order_item_id; only where staff fill the link). Time = working days
 * from the order's new → accepted row to the approval of the first approved PO linked to the line; counted in the month
 * of that approval, credited to the PO's creator. Median, ≤ 2 working days. Backorder lines of accepted orders with no
 * approved PO line at month end are a team control figure.
 */
class BackorderCover extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::BackorderCover;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $asOf = self::asOf($period);
        // The first approved PO line per backorder order line.
        $lines = PurchaseOrderItem::query()->whereNotNull('order_item_id')
            ->whereHas('orderItem', fn (Builder $query) => $query->where('is_backorder', true))
            ->whereHas('purchaseOrder', fn (Builder $query) => $query->whereNotNull('approved_at')->where('approved_at', '<', $to))
            ->with(['purchaseOrder:id,number,company_id,created_by,approved_at', 'purchaseOrder.company:id,legal_name,short_name', 'orderItem:id,order_id,name'])
            ->get(['id', 'purchase_order_id', 'order_item_id', 'name'])
            ->sortBy(fn (PurchaseOrderItem $line): string => (string) $line->purchaseOrder->approved_at)
            ->unique('order_item_id')
            ->filter(fn (PurchaseOrderItem $line): bool => $line->purchaseOrder->approved_at->gte($from));
        $result = [];

        if ($lines->isNotEmpty()) {
            $orderIds = $lines->pluck('orderItem.order_id')->unique()->all();
            $accepted = DocumentStatusHistory::query()->where('documentable_type', (new Order)->getMorphClass())->whereIn('documentable_id', $orderIds)
                ->where('to_status', OrderStatus::Accepted->value)->where('from_status', OrderStatus::New->value)
                ->orderBy('id')->get(['documentable_id', 'created_at'])->keyBy('documentable_id');
            $sla = $this->slaHours();

            foreach ($lines as $line) {
                $acceptedAt = $accepted->get((string) $line->orderItem->order_id)?->created_at;
                $po = $line->purchaseOrder;

                if ($acceptedAt === null || $po->created_by === null) {
                    continue;
                }

                $hours = $this->hours->between($acceptedAt, $po->approved_at);
                $hit = $hours <= $sla;
                self::add($result, (int) $po->created_by, [
                    'type' => $po->getMorphClass(), 'id' => (string) $po->id, 'number' => $po->number, 'title' => $line->name,
                    'client' => $po->company?->short_name ?: $po->company?->legal_name,
                    'date' => self::day($acceptedAt), 'date2' => self::day($po->approved_at),
                    'result' => $hit ? 'on_time' : 'late', 'value' => round($hours / $this->hours->dayLength(), 2), 'value_unit' => 'days',
                ], $hit, value: $hours / $this->hours->dayLength());
            }
        }

        // Backorder lines of accepted orders with no approved PO line by the month end (or now): the team's backlog.
        $uncovered = OrderItem::query()->where('is_backorder', true)
            ->whereHas('order', fn (Builder $query) => $query->where('status', OrderStatus::Accepted->value))
            ->whereDoesntHave('purchaseOrderItems', fn (Builder $query) => $query->whereHas('purchaseOrder', fn (Builder $po) => $po->whereNotNull('approved_at')->where('approved_at', '<=', $asOf)))
            ->count();

        foreach ($this->team(self::blank()) as $userId => $blank) {
            $result[$userId] ??= $blank;
            $result[$userId]['control']['uncovered_backorders'] = $uncovered;
        }

        return self::finish($result);
    }
}
