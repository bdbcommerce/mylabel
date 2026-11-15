{{--
    Read-only lines of a sales document (offers, orders). Prices are VAT-inclusive.
    One row per line at every width (user, 2026-10-18; replaced the cards below 42rem): # · name with the SKU on
    the same line · qty with unit · price · disc. · total, all on one text line. The price source is a small marker
    before the price: M manual (amber), A price agreement (blue), none = price type. Sized by its own width
    (container query): below 36rem the # and SKU hide, markers become dots, and tapping a name expands that row
    (full name, SKU, price source, VAT). A legend and the total sit in the footer.
    Pass :totals="false" when the totals are shown elsewhere (the document panel).
    :stock (orders): per item id [flag => short | was_short | null, detail => text]: a short line gets an amber left
    bar and a "Short" pill before its name (grey "Was short" once the order is delivered or cancelled), and the
    detail (reservation, warehouse, availability) is added to the row expansion.
--}}
@props(['document', 'items', 'totals' => true, 'stock' => []])

@php($formatQty = fn ($qty) => rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.'))
@php($unavailableReason = fn ($item): ?string => $item->product_id === null ? 'deleted' : ($item->relationLoaded('product') ? \App\Models\Product::unavailableReason($item->product) : null))
@php($marker = fn ($item): ?string => match ($item->price_source) { \App\Enums\PriceSource::Manual => 'manual', \App\Enums\PriceSource::Agreement => 'agreement', default => null })

<div {{ $attributes->class('@container') }} x-data="{ expanded: null }" data-lines="one-row">
    @if ($items->isEmpty())
        <x-crm.empty-state icon="products" :title="__('crm.documents.no_lines')" hint="" />
    @else
        <table class="crm-lines w-full table-fixed border-collapse text-[13px] tabular-nums">
            <thead>
                <tr class="text-[11.5px] font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase">
                    <th scope="col" class="hidden w-10 border-b border-line px-2 py-2.5 text-left @xl:table-cell @xl:px-4">#</th>
                    <th scope="col" class="border-b border-line px-2 py-2.5 text-left @xl:px-3">{{ __('crm.documents.product') }}</th>
                    <th scope="col" class="w-[54px] truncate border-b border-line px-1.5 py-2.5 text-right @xl:w-24">{{ __('crm.documents.qty') }}</th>
                    <th scope="col" class="w-[72px] truncate border-b border-line px-1.5 py-2.5 text-right @xl:w-32">{{ __('crm.documents.unit_price') }}</th>
                    <th scope="col" class="w-9 truncate border-b border-line px-1.5 py-2.5 text-right @xl:w-16" title="{{ __('crm.documents.discount') }}">%</th>
                    <th scope="col" class="w-[80px] truncate border-b border-line px-2 py-2.5 text-right @xl:w-32 @xl:px-4">{{ __('crm.documents.line_total') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($items as $item)
                    @php($source = $marker($item))
                    @php($reason = $unavailableReason($item))
                    @php($lineStock = $stock[$item->id] ?? null)
                    @php($stockFlag = $lineStock['flag'] ?? null)
                    <tr wire:key="line-{{ $item->id }}" @class(['border-b border-line align-middle last:border-b-0', 'shadow-[inset_3px_0_0_#f59e0b]' => $stockFlag === 'short']) data-line-row @if ($stockFlag) data-stock-flag="{{ $stockFlag }}" @endif>
                        <td class="hidden px-2 py-3 text-ink-soft @xl:table-cell @xl:px-4">{{ $item->line_no }}</td>
                        <td class="px-2 py-3 @xl:px-3">
                            <button type="button" @class(['-my-3 block min-h-11 w-full cursor-pointer truncate py-3 text-left font-semibold @xl:my-0 @xl:min-h-0 @xl:py-0', '@xl:cursor-default' => $lineStock === null])
                                    x-on:click="expanded = expanded === {{ $item->id }} ? null : {{ $item->id }}"
                                    x-bind:aria-expanded="(expanded === {{ $item->id }}).toString()" aria-expanded="false" aria-controls="line-more-{{ $item->id }}"
                                    title="{{ $item->name }}">
                                @if ($stockFlag)
                                    <span @class(['mr-1 inline-flex rounded px-1.5 align-middle text-[10.5px] leading-4 font-bold', 'bg-warn-bg text-warn-fg' => $stockFlag === 'short', 'bg-muted-bg text-muted-fg' => $stockFlag === 'was_short']) data-short-pill>{{ __('orders.lines.'.$stockFlag) }}</span>
                                @endif
                                {{ $item->name }}<span class="hidden font-mono text-xs font-normal text-ink-soft @xl:inline"> · {{ $item->sku ?? '—' }}</span>
                            </button>
                            @if ($reason)
                                <x-crm.badge tone="warn" class="mt-1">{{ __('crm.documents.'.$reason.'_product') }}</x-crm.badge>
                            @endif
                            {{-- S4: a product with no price (a website request's "price on request" item) waits for a manual price. --}}
                            @if ($item->price_source !== \App\Enums\PriceSource::Manual && (float) $item->unit_price <= 0)
                                <x-crm.badge tone="warn" class="mt-1" data-price-needed>{{ __('website.crm.offer.price_needed') }}</x-crm.badge>
                            @endif
                        </td>
                        <td class="truncate px-1.5 py-3 text-right whitespace-nowrap">{{ $formatQty($item->qty) }} <span class="text-xs text-ink-soft">{{ \App\Models\Product::unitLabel($item->unit) }}</span></td>
                        <td class="truncate px-1.5 py-3 text-right whitespace-nowrap">
                            @if ($source)
                                <span @class([
                                    'mr-0.5 inline-flex size-2 rounded-full align-middle @xl:size-auto @xl:rounded @xl:px-1 @xl:text-[10px] @xl:leading-4 @xl:font-bold',
                                    'bg-amber-500 @xl:bg-warn-bg @xl:text-warn-fg' => $source === 'manual',
                                    'bg-blue-500 @xl:bg-info-bg @xl:text-info-fg' => $source === 'agreement',
                                ]) title="{{ __("crm.offer_ui.line.{$source}_hint") }}" data-price-marker="{{ $source }}"><span class="sr-only @xl:not-sr-only">{{ __("crm.offer_ui.line.{$source}") }}</span></span>
                            @endif
                            <x-crm.money :amount="$item->unit_price" :currency="false" />
                        </td>
                        <td class="truncate px-1.5 py-3 text-right text-ink-soft">{{ (float) $item->discount_pct > 0 ? (float) $item->discount_pct.'%' : '—' }}</td>
                        <td class="truncate px-2 py-3 text-right font-semibold @xl:px-4"><x-crm.money :amount="$item->line_total" :currency="false" /></td>
                    </tr>
                    <tr id="line-more-{{ $item->id }}" wire:key="line-more-{{ $item->id }}" x-show="expanded === {{ $item->id }}" x-cloak class="border-b border-line bg-canvas">
                        <td colspan="6" class="px-3 py-2.5 text-[12.5px] break-words text-ink-soft">
                            <span class="font-semibold text-ink">{{ $item->name }}</span>
                            · <span class="font-mono">{{ $item->sku ?? '—' }}</span>
                            · {{ __('crm.offer_ui.line.source') }}: {{ __('crm.documents.price_source.'.$item->price_source->value) }}
                            · {{ __('crm.offer_ui.line.vat', ['rate' => (float) $item->vat_rate, 'amount' => number_format((float) $item->vat_amount, 0, ',', "\u{00A0}")]) }}
                            @if (filled($lineStock['detail'] ?? null))
                                <span class="mt-1 block text-ink" data-stock-detail>{{ $lineStock['detail'] }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td class="hidden @xl:table-cell"></td>
                    <td colspan="4" class="px-2 pt-3 pb-1 text-[11.5px] text-ink-soft @xl:px-3">{{ __('crm.offer_ui.line.legend') }}</td>
                    <td class="px-2 pt-3 pb-1 text-right font-bold @xl:px-4"><x-crm.money :amount="$document->total" :currency="false" /></td>
                </tr>
            </tfoot>
        </table>
    @endif

    @if ($totals)
        <x-crm.document-totals :document="$document" :items="$items" class="border-t border-line px-4 py-4 sm:ml-auto sm:max-w-sm sm:px-4.5" />
    @endif
</div>
