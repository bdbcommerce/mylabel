<?php

namespace App\Services\Documents;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptExpenseAllocation;
use App\Models\GoodsReceiptItem;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * What a viewer may see of a goods receipt (S12 D2 rule, addendum §2): everyone with goods-receipts.view gets the
 * lines (qty, rejects, condition, serials), but expenses and the landed cost only when GoodsReceiptPolicy::viewMoney
 * allows (admin, purchase manager, finance). Screens build from this, so money never reaches a view it shouldn't.
 *
 * Landed cost (addendum §3 "Display", Q14: an estimate, 1C's cost is authoritative): per accepted line the PO net unit
 * price, the net expenses on the line, per unit, the landed unit cost (unit values whole sums for display) and the
 * line's landed total (exact). A posted receipt uses the allocations stored at approval; a draft previews the split
 * of its current expenses (an expense that can't be split yet is listed in errors).
 */
class GoodsReceiptView
{
    public function __construct(private ReceiptExpenseAllocator $allocator) {}

    public static function showsMoney(User $viewer, ?GoodsReceipt $receipt = null): bool
    {
        return Gate::forUser($viewer)->allows('viewMoney', $receipt ?? GoodsReceipt::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function for(GoodsReceipt $receipt, User $viewer): array
    {
        $money = self::showsMoney($viewer, $receipt);
        $receipt->loadMissing(['items.purchaseOrderItem', 'items.product', 'purchaseOrder']);

        $data = [
            'id' => $receipt->id,
            'number' => $receipt->number,
            'status' => $receipt->status->value,
            'status_label' => $receipt->status->label(),
            'waiting' => $receipt->isWaiting(),
            'returned' => $receipt->isReturned(),
            'return_comment' => $receipt->isReturned() ? $receipt->return_comment : null,
            'self_approved' => (bool) $receipt->self_approved,
            'purchase_order_id' => $receipt->purchase_order_id,
            'purchase_order_number' => $receipt->purchaseOrder?->number,
            'received_at' => $receipt->received_at?->toIso8601String(),
            'supplier_delivery_note' => $receipt->supplier_delivery_note,
            'money_visible' => $money,
            'lines' => $receipt->items->map(fn (GoodsReceiptItem $item): array => [
                'id' => $item->id,
                'line_no' => (int) $item->line_no,
                'purchase_order_item_id' => (int) $item->purchase_order_item_id,
                'name' => $item->purchaseOrderItem?->name,
                'sku' => $item->purchaseOrderItem?->sku,
                'unit' => $item->purchaseOrderItem?->unit,
                'qty_received' => (float) $item->qty_received,
                'qty_rejected' => (float) $item->qty_rejected,
                'reject_reason_code' => $item->reject_reason_code?->value,
                'reject_reason_text' => $item->reject_reason_text,
                'condition' => $item->condition?->value,
                'supplier_warranty_months' => $item->supplier_warranty_months,
                'serials' => $item->serialList(),
            ])->values()->all(),
        ];

        if ($money) {
            $data['expenses'] = $receipt->expenses()->with('provider')->get()->map(fn (GoodsReceiptExpense $expense): array => [
                'id' => $expense->id,
                'type' => $expense->type->value,
                'type_text' => $expense->type_text,
                'provider' => $expense->providerLabel(),
                'provider_company_id' => $expense->provider_company_id,
                'amount' => (float) $expense->amount,
                'vat_rate' => (float) $expense->vat_rate,
                'vat_amount' => (float) $expense->vat_amount,
                'net_amount' => $expense->netAmount(),
                'allocation_method' => $expense->allocation_method->value,
                'document_number' => $expense->document_number,
                'document_date' => $expense->document_date?->toDateString(),
                'cancelled' => $expense->cancelled_at !== null,
                'external_1c_number' => $expense->external_1c_number,
            ])->values()->all();
            $data['landed_cost'] = $this->landedCost($receipt);
        }

        return $data;
    }

    /**
     * @return array{lines: list<array{goods_receipt_item_id: int, line_no: int, name: ?string, qty: float, unit_net: float, line_net: float, expenses: float, expense_per_unit: float, landed_unit: float, landed_total: float}>, total: array{line_net: float, expenses: float, landed_total: float}, errors: array<int, string>}
     */
    public function landedCost(GoodsReceipt $receipt): array
    {
        $receipt->loadMissing(['items.purchaseOrderItem', 'items.product']);
        $expenses = $receipt->expenses()->active()->get();
        $perItem = [];
        $errors = [];

        if ($receipt->isPosted()) {
            GoodsReceiptExpenseAllocation::query()->whereIn('goods_receipt_expense_id', $expenses->pluck('id'))->get()
                ->each(function (GoodsReceiptExpenseAllocation $allocation) use (&$perItem): void {
                    $perItem[$allocation->goods_receipt_item_id] = ($perItem[$allocation->goods_receipt_item_id] ?? 0) + (float) $allocation->net_amount;
                });
        } elseif ($receipt->isDraft()) {
            foreach ($expenses as $expense) {
                try {
                    foreach ($this->allocator->allocate($expense, $receipt->items) as $row) {
                        $perItem[$row['goods_receipt_item_id']] = ($perItem[$row['goods_receipt_item_id']] ?? 0) + $row['net_amount'];
                    }
                } catch (Throwable $exception) {
                    $errors[$expense->id] = $exception->getMessage();
                }
            }
        }

        $lines = [];

        foreach ($receipt->items->sortBy('line_no') as $item) {
            $qty = Quantity::fromMilli(Quantity::milli($item->qty_received));

            if ($qty <= 0) {
                continue;
            }

            $unitNet = DocumentTotals::netUnitPrice($item->purchaseOrderItem->unit_price, $item->purchaseOrderItem->vat_rate);
            $lineNet = round($unitNet * $qty, 2);
            $lineExpenses = (float) ($perItem[$item->id] ?? 0);

            $lines[] = [
                'goods_receipt_item_id' => $item->id,
                'line_no' => (int) $item->line_no,
                'name' => $item->purchaseOrderItem?->name,
                'qty' => $qty,
                'unit_net' => $unitNet,
                'line_net' => $lineNet,
                'expenses' => $lineExpenses,
                'expense_per_unit' => DocumentTotals::wholeSum($lineExpenses / $qty),
                'landed_unit' => DocumentTotals::wholeSum($unitNet + $lineExpenses / $qty),
                'landed_total' => round($lineNet + $lineExpenses, 2),
            ];
        }

        return [
            'lines' => $lines,
            'total' => [
                'line_net' => round(array_sum(array_column($lines, 'line_net')), 2),
                'expenses' => round(array_sum(array_column($lines, 'expenses')), 2),
                'landed_total' => round(array_sum(array_column($lines, 'landed_total')), 2),
            ],
            'errors' => $errors,
        ];
    }
}
