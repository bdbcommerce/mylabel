<?php

namespace App\Services\Documents;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * What a viewer may see of a purchase order (S12 D2): everyone with purchase-orders.view gets the document, but
 * prices, line amounts and totals (our cost) only when PurchaseOrderPolicy::viewMoney allows (admin, purchase
 * manager, finance). Screens, prints and exports build from this, so money never reaches a view it shouldn't.
 */
class PurchaseOrderView
{
    /**
     * Money keys left out for viewers without the right.
     */
    public const MONEY_KEYS = ['subtotal', 'vat_total', 'total'];

    public const LINE_MONEY_KEYS = ['unit_price', 'line_total', 'vat_amount'];

    public static function showsMoney(User $viewer, ?PurchaseOrder $purchaseOrder = null): bool
    {
        return Gate::forUser($viewer)->allows('viewMoney', $purchaseOrder ?? PurchaseOrder::class);
    }

    /**
     * The PO as plain data for $viewer; money keys are absent (not null) when hidden, plus money_visible.
     *
     * @return array<string, mixed>
     */
    public static function for(PurchaseOrder $purchaseOrder, User $viewer): array
    {
        $money = self::showsMoney($viewer, $purchaseOrder);
        $purchaseOrder->loadMissing(['items', 'company' => fn ($query) => $query->withTrashed()]);

        $header = [
            'id' => $purchaseOrder->id,
            'number' => $purchaseOrder->number,
            'status' => $purchaseOrder->status->value,
            'status_label' => $purchaseOrder->status->label(),
            'company_id' => $purchaseOrder->company_id,
            'supplier' => $purchaseOrder->company?->displayName(),
            'expected_at' => $purchaseOrder->expected_at?->toDateString(),
            'language' => $purchaseOrder->language,
            'supplier_ref' => $purchaseOrder->supplier_ref,
            'currency' => $purchaseOrder->currency,
            'submitted_at' => $purchaseOrder->submitted_at?->toIso8601String(),
            'approved_at' => $purchaseOrder->approved_at?->toIso8601String(),
            'auto_approved' => $purchaseOrder->isAutoApproved(),
            'self_approved' => (bool) $purchaseOrder->self_approved,
            'sent_at' => $purchaseOrder->sent_at?->toIso8601String(),
            'external_1c_number' => $purchaseOrder->external_1c_number,
            'money_visible' => $money,
        ];

        if ($money) {
            $header += [
                'subtotal' => (float) $purchaseOrder->subtotal,
                'vat_total' => (float) $purchaseOrder->vat_total,
                'total' => (float) $purchaseOrder->total,
            ];
        }

        $header['lines'] = $purchaseOrder->items->map(fn (PurchaseOrderItem $item): array => [
            'id' => $item->id,
            'line_no' => (int) $item->line_no,
            'product_id' => $item->product_id,
            'sku' => $item->sku,
            'name' => $item->name,
            'unit' => $item->unit,
            'qty' => (float) $item->qty,
            'vat_rate' => (float) $item->vat_rate,
            ...($money ? [
                'unit_price' => (float) $item->unit_price,
                'line_total' => (float) $item->line_total,
                'vat_amount' => (float) $item->vat_amount,
            ] : []),
        ])->values()->all();

        return $header;
    }
}
