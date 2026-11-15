{{--
    One row per line at every width (user, 2026-10-18): name · qty with unit · price · discount · total, on one text
    line. A long name is cut with "…"; tapping it shows the full name and SKU for that row only. There is room for one
    price and one total: they are excl. VAT only when the template prints that column excl. VAT alone, else incl. VAT
    ("both" shows the incl. value here); the caption says which.
--}}
@php($doc = \App\Services\Documents\OfferDocument::class)
@php($totals = \App\Services\Documents\DocumentTotals::class)
@php($priceExcl = $priceVat === \App\Enums\VatDisplay::Excl)
@php($sumExcl = $amountVat === \App\Enums\VatDisplay::Excl)
@php($caption = match (true) { $priceExcl && $sumExcl => 'caption_excl', $priceExcl => 'caption_price_excl', $sumExcl => 'caption_sum_excl', default => 'caption' })
<div>
    <table class="lt">
        <colgroup><col><col style="width: 52px"><col style="width: 66px"><col style="width: 36px"><col style="width: 76px"></colgroup>
        <thead>
            <tr>
                <th scope="col">{{ __('offer_document.compact.name') }}</th>
                <th scope="col">{{ __('offer_document.compact.qty') }}</th>
                <th scope="col">{{ __('offer_document.compact.price') }}</th>
                <th scope="col">{{ __('offer_document.compact.discount') }}</th>
                <th scope="col">{{ __('offer_document.compact.sum') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                <tr data-line>
                    <td>
                        {{-- S11b: the template's "Mahsulot rasmlari" tick adds a small product image before the name. --}}
                        <span class="nm-wrap">
                            @if ($src = ($lineImages ?? [])[$item->id] ?? null)<img class="lt-img" src="{{ $src }}" alt="" width="28" height="28" loading="lazy">@endif
                            <button type="button" class="nm" aria-expanded="false" aria-controls="line-more-{{ $loop->index }}" title="{{ $item->name }}">{{ $item->name }}</button>
                        </span>
                    </td>
                    <td>{{ $doc::quantity($item->qty) }} <span class="u">{{ $doc::unit($item->unit) }}</span></td>
                    <td>{{ $doc::money($priceExcl ? $totals::netUnitPrice($item->unit_price, $item->vat_rate) : $item->unit_price) }}</td>
                    <td>{{ (float) $item->discount_pct > 0 ? (float) $item->discount_pct.'%' : '—' }}</td>
                    <td class="tot">{{ $doc::money($sumExcl ? $totals::netLineTotal($item->line_total, $item->vat_amount) : $item->line_total) }}</td>
                </tr>
                <tr class="more" id="line-more-{{ $loop->index }}" hidden>
                    <td colspan="5">{{ $item->name }}@if ($item->sku) · {{ __('offer_document.columns.sku') }}: {{ $item->sku }}@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="lt-cap">{{ __('offer_document.compact.'.$caption) }}</div>
</div>
