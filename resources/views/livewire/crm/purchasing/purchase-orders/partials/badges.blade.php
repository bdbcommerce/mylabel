@php($syncMode = $syncBadge ?? 'legacy')
{{--
    A PO's status badge and flags (S12 spec §0): auto-approved (money roles only), self-approved (D3), a receipt
    waiting for approval, the 1C state (never on drafts / pending) and the manual 1C reminder (G28).
--}}
@php($money = \App\Services\Documents\PurchaseOrderView::showsMoney(auth()->user(), $purchaseOrder))
<x-crm.badge :tone="$purchaseOrder->status->tone()" data-status="{{ $purchaseOrder->status->value }}">{{ $purchaseOrder->status->label() }}</x-crm.badge>
@if ($money && $purchaseOrder->isAutoApproved() && $purchaseOrder->status !== \App\Enums\PurchaseOrderStatus::Cancelled)
    <x-crm.badge tone="muted" data-flag="auto-approved">{{ __('purchasing.flags.auto_approved') }}</x-crm.badge>
@endif
@if ($purchaseOrder->self_approved)
    <x-crm.badge tone="warn" data-flag="self-approved">{{ __('purchasing.flags.self_approved') }}</x-crm.badge>
@endif
@if ($purchaseOrder->relationLoaded('goodsReceipts') && $purchaseOrder->goodsReceipts->contains(fn ($receipt) => $receipt->isWaiting()))
    <x-crm.badge tone="warn" data-flag="receipt-waiting">{{ __('purchasing.flags.receipt_waiting') }}</x-crm.badge>
@endif
@if ($purchaseOrder->needsManualOneCCancel() || $purchaseOrder->needsManualOneCClose())
    <x-crm.badge tone="bad" data-flag="manual-1c">{{ __($purchaseOrder->needsManualOneCCancel() ? 'purchasing.flags.cancel_in_1c' : 'purchasing.flags.close_in_1c') }}</x-crm.badge>
@elseif ($purchaseOrder->sync_state !== null && in_array($purchaseOrder->status, \App\Models\PurchaseOrder::ONE_C_STATUSES, true))
    @if ($syncMode === 'legacy')<x-crm.sync-badge :state="$purchaseOrder->sync_state" :awaiting="$purchaseOrder->awaitsSupplierInOneC() ? 'supplier' : null" />@endif
@endif
@if ($syncMode === 'status')
    <x-crm.sync-status :document="$purchaseOrder" />
@endif
