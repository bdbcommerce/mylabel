{{--
    The line table of the offer and order documents. $cols comes from OfferDocument::lineColumns() (the order without a
    template passes its fixed set, with "name_sku": the SKU under the name). Excl. VAT values are display only
    (DocumentTotals::netUnitPrice() / netLineTotal()). A table with an excl. VAT column and 9+ columns uses a smaller
    font and padding so every number stays on one line on A4 (without excl. columns the table is as it always was).
    S11b: the "image" column (template tick) shows $lineImages[line id], a 36 px thumbnail (PNG data: URI in the PDF).
--}}
@php($doc = \App\Services\Documents\OfferDocument::class)
@php($totals = \App\Services\Documents\DocumentTotals::class)
@php($right = ['qty', 'price_excl', 'price', 'discount', 'sum_excl', 'sum', 'vat'])
@php($boldSum = in_array('sum', $cols, true) ? 'sum' : 'sum_excl')
@php($wide = count($cols) >= 9 && array_intersect(['price_excl', 'sum_excl'], $cols) !== [])
<table @class(['d-lines', 'd-wide' => $wide]) data-line-columns="{{ implode(',', $cols) }}">
    <thead>
        <tr>
            @foreach ($cols as $column)
                <th style="background: {{ $accent }}" @class(['num' => in_array($column, $right, true)])>{{ __('offer_document.columns.'.($column === 'name_sku' ? 'name' : $column)) }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($items as $index => $item)
            <tr @class(['z' => $index % 2 === 1])>
                @foreach ($cols as $column)
                    <td @class(['num' => in_array($column, $right, true)]) @if ($column === 'n') style="width: 18px" @elseif ($column === 'image') style="width: 38px; padding-top: 2px; padding-bottom: 2px" @endif>
                        @switch($column)
                            @case('n'){{ $index + 1 }}@break
                            @case('image')@if ($src = ($lineImages ?? [])[$item->id] ?? null)<img src="{{ $src }}" alt="" class="d-thumb" style="width: 36px; height: 36px">@endif @break
                            @case('sku'){{ $item->sku }}@break
                            @case('name'){{ $item->name }}@if (! in_array('unit', $cols, true)) <span style="color: #6b7280">({{ $doc::unit($item->unit) }})</span>@endif @break
                            @case('name_sku'){{ $item->name }}@if ($item->sku)<br><span style="color: #6b7280; font-size: 9px">{{ $item->sku }}</span>@endif @break
                            @case('unit'){{ $doc::unit($item->unit) }}@break
                            @case('qty'){{ $doc::quantity($item->qty) }}@break
                            @case('price_excl'){{ $doc::money($totals::netUnitPrice($item->unit_price, $item->vat_rate)) }}@break
                            @case('price'){{ $doc::money($item->unit_price) }}@break
                            @case('discount'){{ (float) $item->discount_pct > 0 ? (float) $item->discount_pct.'%' : '—' }}@break
                            @case('sum_excl')@if ($boldSum === 'sum_excl')<b>{{ $doc::money($totals::netLineTotal($item->line_total, $item->vat_amount)) }}</b>@else{{ $doc::money($totals::netLineTotal($item->line_total, $item->vat_amount)) }}@endif @break
                            @case('sum')<b>{{ $doc::money($item->line_total) }}</b>@break
                            @case('vat'){{ $doc::money($item->vat_amount) }}@break
                        @endswitch
                    </td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
