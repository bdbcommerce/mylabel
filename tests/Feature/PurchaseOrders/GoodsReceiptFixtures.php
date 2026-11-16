<?php

namespace Tests\Feature\PurchaseOrders;

use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Documents\GoodsReceiptWorkflow;

/**
 * On top of PurchaseOrderFixtures: an auto-approved PO (10 000 000 sums, at the threshold) of 3 serialized printers at
 * 3 000 000 and 100 label rolls at 10 000, and helpers to count, submit and approve receipts against it.
 */
trait GoodsReceiptFixtures
{
    use PurchaseOrderFixtures;

    protected function receipts(): GoodsReceiptWorkflow
    {
        return app(GoodsReceiptWorkflow::class);
    }

    protected function orderedPo(): PurchaseOrder
    {
        $draft = $this->draft([[$this->printer, 3, 3_000_000], [$this->labels, 100, 10_000]]);

        return $this->workflow()->submit($draft, $this->purchaser)->load('items');
    }

    /**
     * Lines for the receipt: [printer accepted, printer serials, labels accepted, labels rejected].
     *
     * @param  list<string>  $serials
     * @return list<array<string, mixed>>
     */
    protected function lines(PurchaseOrder $po, float $printers, array $serials, float $labels, float $labelsRejected = 0): array
    {
        return [
            ['purchase_order_item_id' => $po->items[0]->id, 'qty_received' => $printers, 'serials' => $serials, 'supplier_warranty_months' => 12],
            ['purchase_order_item_id' => $po->items[1]->id, 'qty_received' => $labels, 'qty_rejected' => $labelsRejected]
            + ($labelsRejected > 0 ? ['reject_reason_code' => 'damaged'] : []),
        ];
    }

    /**
     * @param  list<string>  $serials
     */
    protected function counted(PurchaseOrder $po, float $printers = 2, array $serials = ['SN-1', 'SN-2'], float $labels = 100, ?User $by = null, float $labelsRejected = 0): GoodsReceipt
    {
        return $this->receipts()->create($po, $by ?? $this->purchaser, [], $this->lines($po, $printers, $serials, $labels, $labelsRejected));
    }

    /**
     * @param  list<string>  $serials
     */
    protected function waiting(PurchaseOrder $po, ?User $by = null, array $serials = ['SN-1', 'SN-2']): GoodsReceipt
    {
        return $this->receipts()->submit($this->counted($po, 2, $serials, by: $by), $by ?? $this->purchaser);
    }

    protected function posted(PurchaseOrder $po): GoodsReceipt
    {
        return $this->receipts()->approve($this->waiting($po), $this->admin)['receipt'];
    }
}
