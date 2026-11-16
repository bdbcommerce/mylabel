{{--
    A PO's lines (S12 spec §3.4), switched on the container's width (review M1: no sideways scroll at 360 px or in the
    440 px quick view). Below @2xl a two-row card: name + SKU, then qty (or ordered · accepted · open) and the amount.
    From @2xl a table: before receiving product, qty (+ price, VAT, amount for money roles); once anything is received
    product, ordered, accepted, open (+ amount). Money is absent for D2 roles with a quiet "no prices" note.
--}}
@php($po = $purchaseOrder)
@php($facts = $facts ?? \App\Livewire\Crm\Purchasing\PurchaseOrderFacts::for($po))
@php($money = \App\Services\Documents\PurchaseOrderView::showsMoney(auth()->user(), $po))
@php($receiving = $facts->anythingReceived())
@php($qty = fn ($value) => \App\Services\Documents\OfferDocument::quantity($value))
@php($th = 'border-b border-line px-3 py-2.5 text-xs font-semibold tracking-wide text-ink-soft uppercase')

@if ($po->items->isEmpty())
    <p class="px-4 py-8 text-center text-sm text-ink-soft sm:px-4.5" data-no-lines>{{ __('purchasing.po.no_lines') }}</p>
@else
    <div class="@container" data-po-lines>
        <ul class="divide-y divide-line @2xl:hidden">
            @foreach ($po->items as $item)
                @php($unit = \App\Models\Product::unitLabel($item->unit))
                @php($received = $facts->receivedOf($item->id))
                @php($open = max(0, round((float) $item->qty - $received, 3)))
                <li wire:key="po-line-card-{{ $item->id }}" @class(['px-4 py-3 text-sm', 'shadow-[inset_3px_0_0_var(--color-amber-400)]' => $receiving && $received > 0 && $open > 0]) data-line-card="{{ $item->line_no }}">
                    <b class="block break-words">{{ $item->line_no }}. {{ $item->name }}</b>
                    <span class="block font-mono text-xs break-all text-ink-soft">{{ $item->sku }}</span>
                    <div class="mt-1 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 text-[13px]">
                        @if ($receiving)
                            <span>{{ __('purchasing.fields.ordered_short') }} {{ $qty($item->qty) }} · {{ __('purchasing.fields.received_short') }} {{ $qty($received) }} · <b @class(['text-ok-fg' => $open <= 0])>{{ __('purchasing.fields.open') }} {{ $qty($open) }}</b> {{ $unit }}</span>
                        @else
                            <span>{{ $qty($item->qty) }} {{ $unit }}@if ($money) × <x-crm.money :amount="$item->unit_price" :currency="false" /> · {{ __('purchasing.fields.vat') }} {{ (float) $item->vat_rate }}%@endif</span>
                        @endif
                        @if ($money)<x-crm.money :amount="$item->line_total" class="font-semibold" />@endif
                    </div>
                </li>
            @endforeach
        </ul>

        <table class="hidden w-full table-fixed border-collapse text-[13px] @2xl:table">
            <thead>
                <tr>
                    <th class="{{ $th }} w-[44%] text-left">{{ __('purchasing.fields.product') }}</th>
                    @if ($receiving)
                        <th class="{{ $th }} text-right">{{ __('purchasing.fields.ordered') }}</th>
                        <th class="{{ $th }} text-right">{{ __('purchasing.fields.received') }}</th>
                        <th class="{{ $th }} text-right">{{ __('purchasing.fields.open') }}</th>
                    @else
                        <th class="{{ $th }} text-right">{{ __('purchasing.fields.qty') }}</th>
                        @if ($money)
                            <th class="{{ $th }} text-right">{{ __('purchasing.fields.price') }}</th>
                            <th class="{{ $th }} text-right">{{ __('purchasing.fields.vat') }}</th>
                        @endif
                    @endif
                    @if ($money)<th class="{{ $th }} text-right">{{ __('purchasing.fields.line_total') }}</th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($po->items as $item)
                    @php($unit = \App\Models\Product::unitLabel($item->unit))
                    @php($received = $facts->receivedOf($item->id))
                    @php($open = max(0, round((float) $item->qty - $received, 3)))
                    <tr wire:key="po-line-{{ $item->id }}" @class(['border-b border-line align-top last:border-b-0', 'shadow-[inset_3px_0_0_var(--color-amber-400)]' => $receiving && $received > 0 && $open > 0]) data-line="{{ $item->line_no }}">
                        <td class="px-3 py-3">
                            <span class="block font-semibold break-words">{{ $item->line_no }}. {{ $item->name }}</span>
                            <span class="block font-mono text-xs break-all text-ink-soft">{{ $item->sku }}</span>
                            @if ($receiving && $money)
                                <span class="mt-0.5 block text-xs text-ink-soft" data-line-price>{{ \App\Services\Documents\OfferDocument::money($item->unit_price) }} · {{ __('purchasing.fields.vat') }} {{ (float) $item->vat_rate }}%</span>
                            @endif
                        </td>
                        @if ($receiving)
                            <td class="px-3 py-3 text-right tabular-nums">{{ $qty($item->qty) }} {{ $unit }}</td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ $qty($received) }}</td>
                            <td @class(['px-3 py-3 text-right font-semibold tabular-nums', 'text-ok-fg' => $open <= 0])>{{ $qty($open) }}</td>
                        @else
                            <td class="px-3 py-3 text-right tabular-nums">{{ $qty($item->qty) }} {{ $unit }}</td>
                            @if ($money)
                                <td class="px-3 py-3 text-right"><x-crm.money :amount="$item->unit_price" :currency="false" /></td>
                                <td class="px-3 py-3 text-right tabular-nums">{{ (float) $item->vat_rate }}%</td>
                            @endif
                        @endif
                        @if ($money)<td class="px-3 py-3 text-right font-semibold"><x-crm.money :amount="$item->line_total" :currency="false" /></td>@endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @unless ($money)
        <p class="border-t border-line px-4 py-2.5 text-[12px] text-ink-soft sm:px-4.5" data-no-money>{{ __('purchasing.po.no_money_note') }}</p>
    @endunless
@endif
