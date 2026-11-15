{{--
    The order's "Deliveries" panel section (S10 F31, spec §3.6): per goods line ordered · accepted · on the way · open,
    then each delivery as a native <details> (number, status, 1C state, date, method, courier; lines shipped /
    accepted; recipient and reason). Read-only for everyone; the number links to the delivery only for viewers who
    may open it (deliveries.view + scope). No photos here. Services are done together with the goods.
--}}
@php($quantities = $order->lineQuantities())
@php($goods = array_filter($quantities, fn ($line) => $line['goods']))
@php($summary = $order->deliverySummary())
<x-crm.panel-section name="deliveries" :title="__('deliveries.ui.order.section')">
    <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-order-deliveries>
        @if ($summary === [])
            <p class="text-ink-soft">{{ trans_choice('deliveries.ui.order.none', count($goods), ['count' => count($goods)]) }}</p>
        @else
            <table class="mb-3 w-full text-[12.5px]">
                <thead><tr class="text-left text-ink-soft"><th class="py-1 font-semibold">{{ __('crm.documents.product') }}</th><th class="py-1 text-right font-semibold">{{ __('deliveries.ui.columns.accepted') }}</th><th class="py-1 text-right font-semibold">{{ __('deliveries.ui.columns.on_the_way') }}</th><th class="py-1 text-right font-semibold">{{ __('deliveries.ui.columns.open') }}</th></tr></thead>
                <tbody>
                    @foreach ($order->items as $item)
                        @continue(! isset($goods[$item->id]))
                        @php($line = $goods[$item->id])
                        <tr class="border-t border-line" wire:key="progress-{{ $item->id }}">
                            <td class="py-1.5 pr-2 break-words">{{ $item->name }}</td>
                            <td class="py-1.5 text-right whitespace-nowrap">{{ \App\Services\Documents\OfferDocument::quantity($line['accepted']) }}/{{ \App\Services\Documents\OfferDocument::quantity($line['ordered']) }}</td>
                            <td class="py-1.5 text-right">{{ \App\Services\Documents\OfferDocument::quantity($line['pending']) }}</td>
                            <td class="py-1.5 text-right">{{ $line['accepted'] >= $line['ordered'] ? '✓' : \App\Services\Documents\OfferDocument::quantity($line['open']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($order->items->count() > count($goods))
                <p class="mb-3 text-[12px] text-ink-soft">{{ __('deliveries.ui.order.services_note') }}</p>
            @endif

            <div class="flex flex-col gap-2">
                @foreach ($summary as $entry)
                    @php($deliveryModel = auth()->user()->can('deliveries.view') ? \App\Models\Delivery::find($entry['id']) : null)
                    <details class="rounded-[9px] border border-line" wire:key="order-delivery-{{ $entry['id'] }}" data-order-delivery="{{ $entry['number'] }}">
                        <summary class="flex min-h-11 cursor-pointer flex-wrap items-center gap-1.5 px-3 py-2">
                            @if ($deliveryModel && auth()->user()->can('view', $deliveryModel))
                                <a href="{{ route('crm.deliveries.show', $entry['id']) }}" class="font-mono font-semibold text-primary hover:underline">{{ $entry['number'] }}</a>
                            @else
                                <span class="font-mono font-semibold">{{ $entry['number'] }}</span>
                            @endif
                            <x-crm.badge :tone="$entry['status']->tone()">{{ $entry['status']->label() }}</x-crm.badge>
                            @if (in_array($entry['status'], [\App\Enums\DeliveryStatus::Delivered, \App\Enums\DeliveryStatus::Partial], true))
                                @if ($entry['sync_state'] === null)
                                    <x-crm.badge tone="muted">{{ __('deliveries.ui.sync_not_sent') }}</x-crm.badge>
                                @else
                                    <x-crm.sync-badge :state="$entry['sync_state']" :awaiting-order="$entry['awaits_order_in_1c']" />
                                @endif
                            @endif
                            <span class="block w-full text-[12px] text-ink-soft">
                                {{ ($entry['delivered_at'] ?? $entry['planned_at'])?->translatedFormat('j M') ?? '—' }} · {{ $entry['method']->label() }}@if ($entry['courier']) · {{ $entry['courier'] }}@endif
                            </span>
                        </summary>
                        <div class="border-t border-line px-3 py-2 text-[12.5px]">
                            <ul class="flex flex-col gap-1">
                                @foreach ($entry['lines'] as $line)
                                    <li class="flex justify-between gap-2"><span class="min-w-0 break-words">{{ $line['name'] }}</span><span class="whitespace-nowrap">{{ \App\Services\Documents\OfferDocument::quantity($line['qty']) }} → {{ $line['accepted'] === null ? '—' : \App\Services\Documents\OfferDocument::quantity($line['accepted']) }}</span></li>
                                @endforeach
                            </ul>
                            @if ($entry['recipient'])<p class="mt-1.5 text-ink-soft">{{ __('deliveries.ui.fields.recipient') }}: {{ $entry['recipient'] }}</p>@endif
                            @if ($entry['reason_code'])<p class="mt-0.5 text-warn-fg">{{ __('deliveries.ui.fields.reason') }}: {{ $entry['reason_code']->label() }}@if ($entry['reason_text']) — {{ $entry['reason_text'] }}@endif</p>@endif
                        </div>
                    </details>
                @endforeach
            </div>
        @endif
    </div>
</x-crm.panel-section>
