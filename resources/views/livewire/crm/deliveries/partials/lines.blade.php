{{--
    A delivery's lines (spec §3.3): No. · Product (name + SKU) · Shipped · Accepted (— while pending; a short value
    amber with the shortfall) · Serials (count; values listed under the name). One row each; below 640px SKU and No.
    hide. No prices.
--}}
@php($done = $delivery->isCompleted())
<div class="overflow-x-auto">
    <table class="w-full border-collapse text-sm sm:text-[13px]" data-delivery-lines>
        <thead>
            <tr class="text-left text-xs font-semibold tracking-wide text-ink-soft uppercase">
                <th class="hidden border-b border-line px-4 py-2.5 sm:table-cell">№</th>
                <th class="border-b border-line px-4 py-2.5">{{ __('crm.documents.product') }}</th>
                <th class="border-b border-line px-3 py-2.5 text-right">{{ __('deliveries.ui.columns.shipped') }}</th>
                <th class="border-b border-line px-3 py-2.5 text-right">{{ __('deliveries.ui.columns.accepted') }}</th>
                <th class="hidden border-b border-line px-4 py-2.5 text-right sm:table-cell">{{ __('deliveries.ui.columns.serials') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($delivery->items as $item)
                @php($short = $done && (float) $item->qty_accepted < (float) $item->qty)
                <tr class="border-b border-line last:border-b-0" wire:key="dline-{{ $item->id }}">
                    <td class="hidden px-4 py-3 text-ink-soft sm:table-cell">{{ $item->orderItem?->line_no }}</td>
                    <td class="px-4 py-3">
                        <div class="font-semibold break-words">{{ $item->orderItem?->name }}</div>
                        <div class="hidden font-mono text-xs text-ink-soft sm:block">{{ $item->orderItem?->sku }}</div>
                        @if ($item->serials->isNotEmpty())
                            <div class="mt-1 font-mono text-xs break-all text-ink-soft" data-serials>S/N: {{ $item->serials->pluck('serial')->implode(', ') }}</div>
                        @endif
                    </td>
                    <td class="px-3 py-3 text-right whitespace-nowrap">{{ \App\Services\Documents\OfferDocument::quantity((float) $item->qty) }} {{ \App\Services\Documents\OfferDocument::unit($item->orderItem?->unit) }}</td>
                    <td @class(['px-3 py-3 text-right whitespace-nowrap', 'font-semibold text-warn-fg' => $short])>
                        @if ($done)
                            {{ \App\Services\Documents\OfferDocument::quantity((float) $item->qty_accepted) }}
                            @if ($short)<span class="block text-xs" data-short>{{ __('deliveries.ui.short_by', ['qty' => \App\Services\Documents\OfferDocument::quantity((float) $item->qty - (float) $item->qty_accepted)]) }}</span>@endif
                        @else
                            —
                        @endif
                    </td>
                    <td class="hidden px-4 py-3 text-right text-ink-soft sm:table-cell">{{ $item->orderItem?->product?->is_serialized ? $item->serials->count() : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<p class="border-t border-line px-4 py-2.5 text-[12.5px] text-ink-soft">{{ trans_choice('deliveries.ui.lines_count', $delivery->items->count(), ['count' => $delivery->items->count()]) }} · {{ __('deliveries.ui.no_prices') }}</p>
