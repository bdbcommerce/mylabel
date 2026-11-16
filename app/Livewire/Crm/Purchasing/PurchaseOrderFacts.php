<?php

namespace App\Livewire\Crm\Purchasing;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Documents\GoodsReceiptWorkflow;
use App\Services\Documents\PurchaseOrderExpectations;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\Quantity;

/**
 * What the PO screens show besides the PO itself (S12 spec §3.4): received qty per line from posted receipts, the
 * open draft / waiting receipt, qty still receivable, lateness, waiting age and the threshold. Read-only.
 */
final class PurchaseOrderFacts
{
    /**
     * @param  array<int, int>  $received  thousandths per purchase_order_items.id
     * @param  array<int, int>  $receivable  thousandths per line still open for a new receipt
     */
    private function __construct(
        public readonly array $received,
        public readonly array $receivable,
        public readonly ?GoodsReceipt $openReceipt,
        public readonly bool $hasPosted,
    ) {}

    public static function for(PurchaseOrder $purchaseOrder): self
    {
        $purchaseOrder->loadMissing(['items', 'goodsReceipts']);
        $receipts = $purchaseOrder->goodsReceipts;

        return new self(
            app(PurchaseOrderExpectations::class)->receivedQuantities([$purchaseOrder->id]),
            app(GoodsReceiptWorkflow::class)->openQuantities($purchaseOrder, $purchaseOrder->items, null),
            $receipts->first(fn (GoodsReceipt $receipt): bool => $receipt->status === GoodsReceiptStatus::Draft),
            $receipts->contains(fn (GoodsReceipt $receipt): bool => $receipt->status === GoodsReceiptStatus::Posted),
        );
    }

    public function receivedOf(int $itemId): float
    {
        return Quantity::fromMilli($this->received[$itemId] ?? 0);
    }

    public function anythingReceived(): bool
    {
        return array_sum($this->received) > 0;
    }

    public function canReceiveMore(): bool
    {
        return array_sum($this->receivable) > 0;
    }

    /**
     * An open PO past its expected date (display only, Q14).
     */
    public static function isLate(PurchaseOrder $purchaseOrder): bool
    {
        return in_array($purchaseOrder->status, PurchaseOrder::EXPECTED_STATUSES, true)
            && $purchaseOrder->expected_at !== null && $purchaseOrder->expected_at->lt(today());
    }

    public static function waitingDays(PurchaseOrder $purchaseOrder): int
    {
        return $purchaseOrder->status === PurchaseOrderStatus::PendingApproval && $purchaseOrder->submitted_at !== null
            ? (int) $purchaseOrder->submitted_at->startOfDay()->diffInDays(today())
            : 0;
    }

    /**
     * Who else can approve (review m3): "Rustam" or "Rustam and others".
     */
    public static function otherAdmins(User $user): string
    {
        $names = User::role('admin')->whereKeyNot($user->id)->orderBy('name')->pluck('name');

        return match ($names->count()) {
            0 => '—',
            1 => $names->first(),
            default => __('purchasing.po.and_others', ['name' => $names->first()]),
        };
    }

    public static function threshold(): ?int
    {
        return PurchaseOrderWorkflow::threshold();
    }
}
