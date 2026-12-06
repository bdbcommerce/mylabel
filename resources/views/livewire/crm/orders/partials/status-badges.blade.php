@php($syncMode = $syncBadge ?? 'legacy')
{{--
    An order's badges: status (tone by lifecycle role), "Short: N lines" while accepted (backorder), and the 1C sync
    badge (a new order is never pushed, so it never shows one).
--}}
@php($shortLines = $order->short_lines_count ?? $order->shortLinesCount())
<x-crm.badge :tone="$order->status->tone()" data-status="{{ $order->status->value }}">{{ $order->status->label() }}</x-crm.badge>
@if ($order->status === \App\Enums\OrderStatus::Accepted && $shortLines > 0)
    <x-crm.badge tone="warn" data-short-badge>{{ trans_choice('orders.short_lines', $shortLines, ['count' => $shortLines]) }}</x-crm.badge>
@endif
@if ($order->status === \App\Enums\OrderStatus::Accepted && ($order->completed_deliveries_exist ?? $order->deliveries()->completed()->exists()))
    @php($progress = $order->deliveryProgress())
    <x-crm.badge tone="muted" data-delivery-progress>
        {{ __('deliveries.ui.order.progress', ['done' => $progress['done'], 'total' => $progress['total']]) }}
        <span class="ml-1 inline-block h-1.5 w-[34px] overflow-hidden rounded-full bg-line align-middle" aria-hidden="true"><span class="block h-full bg-primary" style="width: {{ $progress['total'] > 0 ? round($progress['done'] / $progress['total'] * 100) : 0 }}%"></span></span>
    </x-crm.badge>
@endif
@if ($order->status !== \App\Enums\OrderStatus::New)
    @if ($syncMode === 'legacy')<x-crm.sync-badge :state="$order->sync_state" />@endif
@endif
{{-- S11 Part C: shown to admin / finance. --}}
@if ($order->credit_override_at && auth()->user()?->hasAnyRole(['admin', 'finance']))
    <x-crm.badge tone="warn" data-over-credit>{{ __('credit.override.badge') }}</x-crm.badge>
@endif
{{-- S13b: worst state of the e-documents of the order's deliveries and invoices, with counts. --}}
@if ($order->status !== \App\Enums\OrderStatus::New)
    <x-crm.e-document-order-badge :summary="\App\Services\EDocuments\EDocumentDisplay::orderSummary($order)" />
@endif
@if ($syncMode === 'status')
    <x-crm.sync-status :document="$order" />
@endif
