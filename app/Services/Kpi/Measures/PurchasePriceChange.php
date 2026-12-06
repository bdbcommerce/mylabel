<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrderItem;
use Illuminate\Database\Eloquent\Builder;

/**
 * P4 — purchase price vs last price (original review §2.6): lines of purchase orders approved in the month (not
 * cancelled, UZS), credited to the PO's creator. Each line is compared with the same product's line on the latest
 * earlier approved PO (any supplier), net of VAT and discounts: Σ (price − last price) × qty. The figure is that sum as a
 * share of the last prices' value (+ = dearer); the money sum is a control figure. A line with no earlier price is left
 * out (footer). Target ≤ 0; information only.
 */
class PurchasePriceChange extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::PurchasePriceChange;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $approved = fn (Builder $query) => $query->whereNotNull('approved_at')->where('approved_at', '<', $to)
            ->where('status', '!=', PurchaseOrderStatus::Cancelled->value)->where('currency', 'UZS');
        // Only the products bought this month, with their whole earlier price history.
        $products = PurchaseOrderItem::query()->whereNotNull('product_id')
            ->whereHas('purchaseOrder', fn (Builder $query) => $approved($query)->where('approved_at', '>=', $from))->distinct()->pluck('product_id');

        if ($products->isEmpty()) {
            return [];
        }

        $lines = PurchaseOrderItem::query()->whereIn('product_id', $products->all())->whereHas('purchaseOrder', $approved)
            ->with(['purchaseOrder:id,number,company_id,created_by,approved_at', 'purchaseOrder.company:id,legal_name,short_name'])
            ->get(['id', 'purchase_order_id', 'product_id', 'name', 'qty', 'line_total', 'vat_amount'])
            ->sortBy(fn (PurchaseOrderItem $line): string => $line->purchaseOrder->approved_at->format('Y-m-d H:i:s.u').'|'.$line->id)
            ->values();
        $last = [];
        $result = [];
        $sums = [];

        foreach ($lines as $line) {
            $qty = (float) $line->qty;
            $net = $qty > 0 ? ((float) $line->line_total - (float) $line->vat_amount) / $qty : 0.0;
            $previous = $last[$line->product_id] ?? null;
            $last[$line->product_id] = $net;
            $po = $line->purchaseOrder;

            if ($po->approved_at->lt($from) || $po->created_by === null || $qty <= 0) {
                continue;
            }

            $userId = (int) $po->created_by;

            if ($previous === null) {
                self::exclude($result, $userId, 'no_previous_price');

                continue;
            }

            $difference = round(($net - $previous) * $qty, 2);
            $sums[$userId] ??= ['difference' => 0.0, 'base' => 0.0];
            $sums[$userId]['difference'] += $difference;
            $sums[$userId]['base'] += $previous * $qty;
            // For a ceiling the counted item is the bad outcome: a dearer line.
            self::add($result, $userId, [
                'type' => $po->getMorphClass(), 'id' => (string) $po->id, 'number' => $po->number, 'title' => $line->name,
                'client' => $po->company?->short_name ?: $po->company?->legal_name,
                'date' => self::day($po->approved_at),
                'result' => $difference > 0 ? 'dearer' : ($difference < 0 ? 'cheaper' : 'same_price'), 'value' => $difference,
            ], $difference > 0);
        }

        foreach ($sums as $userId => $sum) {
            // The figure is the price change in percent, not the share of dearer lines.
            $result[$userId]['numerator'] = $sum['difference'];
            $result[$userId]['denominator'] = $sum['base'];
            $result[$userId]['control']['price_difference_amount'] = round($sum['difference'], 2);
        }

        return self::finish($result);
    }
}
