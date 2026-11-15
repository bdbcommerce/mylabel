{{--
    An order's read-only lines (x-crm.document-lines) with stock from Accepted on (user, 2026-10-21): a line short at
    acceptance is flagged "Short" while accepted and "Was short" once delivered or cancelled (a flag only, no short
    quantity is stored); its row expansion tells the reservation and today's availability in the default warehouse.
--}}
@php($quick = $quick ?? false)
@php($statusEnum = \App\Enums\OrderStatus::class)
@php($stock = [])
@if ($order->status !== $statusEnum::New)
    @php($availableNow = app(\App\Services\Pricing\StockAvailability::class)->forProducts($order->items->pluck('product_id')->filter()->unique()->values()->all()))
    @php($formatQty = fn ($qty) => \App\Services\Documents\OfferDocument::quantity($qty))
    @foreach ($order->items as $item)
        @php($reservation = $item->reservations->sortByDesc('id')->first())
        @php($unit = \App\Models\Product::unitLabel($item->unit))
        @php($parts = [])
        @if ($reservation)
            @php($parts[] = __('orders.lines.reserved', ['qty' => $formatQty($reservation->qty).' '.$unit, 'warehouse' => $reservation->warehouse?->code ?? '—', 'state' => $reservation->status->label()]))
        @elseif ($item->product?->kind === \App\Enums\ProductKind::Service)
            @php($parts[] = __('orders.lines.service'))
        @endif
        @if ($item->is_backorder)
            @php($parts[] = __('orders.lines.short_when_accepted'))
        @endif
        @if ($item->product_id !== null && $item->product?->kind !== \App\Enums\ProductKind::Service)
            @php($parts[] = __('orders.lines.available_now', ['qty' => $formatQty(max(0, $availableNow[$item->product_id] ?? 0)).' '.$unit]))
        @endif
        @php($stock[$item->id] = [
            'flag' => $item->is_backorder ? ($order->status === $statusEnum::Accepted ? 'short' : 'was_short') : null,
            'detail' => implode(' · ', $parts),
        ])
    @endforeach
@endif
@php($shortCount = $order->items->where('is_backorder', true)->count())

@if ($order->status === $statusEnum::Accepted && $shortCount > 0)
    <p @class(['rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg', 'mx-4 mb-2 sm:mx-4.5' => $quick, 'mx-4 mt-3 sm:mx-4.5' => ! $quick]) data-backorder-note>
        {{ trans_choice('orders.lines.backorder_note', $shortCount, ['count' => $shortCount]) }}
    </p>
@endif
<x-crm.document-lines :document="$order" :items="$order->items" :totals="false" :stock="$stock" />
