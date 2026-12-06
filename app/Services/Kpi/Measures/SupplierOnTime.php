<?php

namespace App\Services\Kpi\Measures;

use App\Enums\GoodsReceiptStatus;
use App\Enums\KpiMeasure;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * P2 — supplier on-time receipt (original review §2.6, guard §7): lines of approved, not cancelled purchase orders whose
 * expected date as it stood at approval (purchase_orders.expected_at_approval, never a later edit) falls in the month
 * and has passed; a hit = the line's accepted qty on posted receipts received by the end of that day covers the ordered
 * qty. Credited to the PO's creator. POs approved before the snapshot existed have no such date: left out (footer, by
 * their current expected date). Supplier-driven, so information only.
 */
class SupplierOnTime extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::SupplierOnTime;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        // QA: ranges with explicit bounds (no whereBetween on date strings, which SQLite compares as text): a due day
        // counts once it has passed in Asia/Tashkent, i.e. before today's start; the month's last day counts once the
        // month has ended.
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $until = $today->lessThan($to) ? $today : $to;
        $result = [];

        if ($until->lessThanOrEqualTo($from)) {
            return [];
        }

        $base = fn (): Builder => PurchaseOrder::query()->whereNotNull('approved_at')->where('status', '!=', PurchaseOrderStatus::Cancelled->value)->whereNotNull('created_by');

        foreach ($base()->whereNull('expected_at_approval')->where('expected_at', '>=', $from)->where('expected_at', '<', $until)->pluck('created_by') as $userId) {
            self::exclude($result, (int) $userId, 'no_expected_at_approval');
        }

        $orders = $base()->where('expected_at_approval', '>=', $from)->where('expected_at_approval', '<', $until)
            ->with(['company:id,legal_name,short_name', 'items:id,purchase_order_id,name,qty'])->get();

        if ($orders->isEmpty()) {
            return self::finish($result);
        }

        $received = PurchaseOrderItem::query()->whereIn('purchase_order_id', $orders->pluck('id')->all())
            ->with(['goodsReceiptItems' => fn ($query) => $query->whereHas('goodsReceipt', fn (Builder $receipt) => $receipt->where('status', GoodsReceiptStatus::Posted->value))
                ->with('goodsReceipt:id,received_at')])
            ->get(['id'])->keyBy('id');

        foreach ($orders as $po) {
            $deadline = CarbonImmutable::parse($po->expected_at_approval->toDateString(), config('app.timezone'))->endOfDay();

            foreach ($po->items as $line) {
                $receipts = $received->get($line->id)?->goodsReceiptItems ?? collect();
                $onTime = (float) $receipts->filter(fn ($item): bool => $item->goodsReceipt instanceof GoodsReceipt && $item->goodsReceipt->received_at->lte($deadline))->sum('qty_received');
                $lastReceipt = $receipts->map(fn ($item) => $item->goodsReceipt?->received_at)->filter()->max();
                $hit = $onTime + 0.0005 >= (float) $line->qty;

                self::add($result, (int) $po->created_by, [
                    'type' => $po->getMorphClass(), 'id' => (string) $po->id, 'number' => $po->number, 'title' => $line->name,
                    'client' => $po->company?->short_name ?: $po->company?->legal_name,
                    'date' => $po->expected_at_approval->toDateString(), 'date2' => self::day($lastReceipt),
                    'result' => $hit ? 'on_time' : 'late',
                ], $hit);
            }
        }

        return self::finish($result);
    }
}
