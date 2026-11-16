<?php

namespace App\Services\Documents;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;

/**
 * "Expected" stock (S12 review G31): the open qty (ordered − received on posted receipts) of approved, sent and
 * partially received POs, per product, for the CRM product card, order editor stock hint and accept preview. For
 * users with purchase-orders.view only; it never changes availability (G32) and never reaches the shop. No money.
 */
class PurchaseOrderExpectations
{
    /**
     * Per product, the POs still expected to bring it, earliest expected date first (no date last).
     *
     * @param  list<int>  $productIds
     * @return array<int, list<array{purchase_order_id: string, number: string, expected_at: ?string, open: float, unit: string}>>
     */
    public function forProducts(array $productIds, ?User $viewer = null): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));

        if ($productIds === [] || ($viewer !== null && ! $viewer->can('purchase-orders.view'))) {
            return [];
        }

        $items = PurchaseOrderItem::query()
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('purchase_order_items.product_id', $productIds)
            ->whereIn('purchase_orders.status', array_map(fn (PurchaseOrderStatus $status): string => $status->value, PurchaseOrder::EXPECTED_STATUSES))
            ->whereNull('purchase_orders.deleted_at')
            ->get([
                'purchase_order_items.id', 'purchase_order_items.product_id', 'purchase_order_items.qty', 'purchase_order_items.unit',
                'purchase_orders.id as purchase_order_id', 'purchase_orders.number', 'purchase_orders.expected_at',
            ]);

        $received = $this->receivedQuantities($items->pluck('purchase_order_id')->unique()->values()->all());
        $result = [];

        foreach ($items as $item) {
            $open = Quantity::milli($item->qty) - ($received[$item->id] ?? 0);

            if ($open <= 0) {
                continue;
            }

            $result[(int) $item->product_id][] = [
                'purchase_order_id' => (string) $item->purchase_order_id,
                'number' => (string) $item->number,
                'expected_at' => $item->expected_at === null ? null : substr((string) $item->expected_at, 0, 10),
                'open' => Quantity::fromMilli($open),
                'unit' => (string) $item->unit,
            ];
        }

        foreach ($result as &$rows) {
            usort($rows, fn (array $a, array $b): int => [$a['expected_at'] === null, $a['expected_at'], $a['number']] <=> [$b['expected_at'] === null, $b['expected_at'], $b['number']]);
        }

        unset($rows);

        return $result;
    }

    /**
     * Total expected open qty per product (one number for a stock hint).
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    public function totals(array $productIds, ?User $viewer = null): array
    {
        return array_map(
            fn (array $rows): float => Quantity::fromMilli(array_sum(array_map(fn (array $row): int => Quantity::milli($row['open']), $rows))),
            $this->forProducts($productIds, $viewer),
        );
    }

    /**
     * Received qty on posted receipts, in thousandths, per purchase_order_items.id of the given POs.
     *
     * @param  list<string>  $purchaseOrderIds
     * @return array<int, int>
     */
    public function receivedQuantities(array $purchaseOrderIds): array
    {
        if ($purchaseOrderIds === []) {
            return [];
        }

        return GoodsReceiptItem::query()
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_items.goods_receipt_id')
            ->whereIn('goods_receipts.purchase_order_id', $purchaseOrderIds)
            ->where('goods_receipts.status', GoodsReceiptStatus::Posted->value)
            ->whereNull('goods_receipts.deleted_at')
            ->whereNotNull('goods_receipt_items.purchase_order_item_id')
            ->groupBy('goods_receipt_items.purchase_order_item_id')
            ->selectRaw('goods_receipt_items.purchase_order_item_id as item_id, SUM(goods_receipt_items.qty_received) as qty')
            ->pluck('qty', 'item_id')
            ->map(fn (mixed $qty): int => Quantity::milli($qty))
            ->all();
    }
}
