@php($syncMode = $syncBadge ?? 'legacy')
{{--
    A delivery's badges: status (pending = info, partial = warn, delivered = ok, cancelled = bad) and, for staff only,
    the 1C state of a completed delivery: waiting / synced / problem, "Waiting for the order in 1C" (muted, never a
    flag), or "Not sent to 1C" when nothing was accepted. "Courier has no access" (F21) for staff.
    $courier: the courier's view (no 1C, no access badge).
--}}
@php($courier = $courier ?? false)
<x-crm.badge :tone="$delivery->status->tone()" data-status="{{ $delivery->status->value }}">{{ $delivery->status->label() }}</x-crm.badge>
@unless ($courier)
    @if ($delivery->isCompleted())
        @if ($delivery->sync_state === null)
            <x-crm.badge tone="muted" data-sync-state="not_sent">{{ __('deliveries.ui.sync_not_sent') }}</x-crm.badge>
        @else
            @if ($syncMode === 'legacy')<x-crm.sync-badge :state="$delivery->sync_state" :awaiting-order="$delivery->awaitsOrderInOneC()" />@endif
        @endif
    @endif
    @if ($delivery->status === \App\Enums\DeliveryStatus::Pending && $delivery->courierLacksAccess())
        <x-crm.badge tone="warn" data-courier-no-access>{{ __('deliveries.ui.courier_no_access') }}</x-crm.badge>
    @endif
@endunless
{{-- S13b: e-document state per type, staff only (couriers see nothing); never money. --}}
@unless ($courier)
    <x-crm.e-document-badges :documents="\App\Services\EDocuments\EDocumentDisplay::current($delivery)" />
@endunless
@if ($syncMode === 'status')
    <x-crm.sync-status :document="$delivery" />
@endif
