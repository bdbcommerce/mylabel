{{--
    The PO for the supplier (S12 G35), one A4 document: the same markup for the print view and dompdf (tables only,
    see offer-document/styles). Data: App\Services\Documents\PurchaseOrderDocument::data(). Rendered in the PO's language.
--}}
@php($doc = \App\Services\Documents\OfferDocument::class)
<div class="ofd">
    @if ($watermark)
        <div class="d-watermark" data-watermark>{{ $watermark }}</div>
    @endif
    <table>
        <tr>
            <td style="width: 46%">
                @if ($logo)<img class="d-logo" src="{{ $logo }}" alt="">@else<span class="d-brand">{{ $company->brandName() }}</span>@endif
            </td>
            <td class="d-co">
                <b>{{ $company->get('legal_name') }}</b><br>
                @if ($company->get('phone')){{ __('offer_document.tel') }} {{ \App\Services\Settings\CompanyDetails::formatPhone($company->get('phone')) }}<br>@endif
                {{ collect([$company->get('email'), $company->get('website')])->filter()->implode(' · ') }}
            </td>
        </tr>
    </table>
    <div class="d-rule"></div>

    <div class="d-h1">{{ __('purchasing.document.title', ['number' => $purchaseOrder->number, 'date' => $date]) }}</div>
    @if ($purchaseOrder->supplier_ref)<div class="d-sub">{{ __('purchasing.document.supplier_ref', ['ref' => $purchaseOrder->supplier_ref]) }}</div>@endif

    <table class="d-party" style="margin-top: 14px">
        <tr>
            <td>
                <div class="d-lbl">{{ __('purchasing.document.buyer') }}</div>
                <b>{{ $company->get('legal_name') }}</b><br>
                @if ($company->get('address')){{ $company->get('address') }}<br>@endif
                @if ($company->get('tax_id')){{ __('offer_document.tin') }}: {{ $company->get('tax_id') }}@endif
            </td>
            <td>
                <div class="d-lbl">{{ __('purchasing.document.supplier') }}</div>
                <b>{{ $supplier?->legal_name }}</b><br>
                @if ($supplier?->tax_id){{ __('offer_document.tin') }}: {{ $supplier->tax_id }}<br>@endif
                @if ($supplier?->is_foreign){{ collect([$supplier->country, $supplier->foreign_registration_no])->filter()->implode(' · ') }}@endif
            </td>
        </tr>
    </table>

    <table class="d-lines" style="margin-top: 12px">
        <thead>
            <tr>
                <th style="width: 5%">№</th>
                <th>{{ __('purchasing.document.product') }}</th>
                <th class="num">{{ __('purchasing.document.qty') }}</th>
                <th class="num">{{ __('purchasing.document.price') }}</th>
                <th class="num">{{ __('purchasing.document.vat') }}</th>
                <th class="num">{{ __('purchasing.document.amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                <tr>
                    <td>{{ $item->line_no }}</td>
                    <td>{{ $item->name }}@if ($item->sku)<br><span style="color: #6b7280; font-size: 9px">{{ $item->sku }}</span>@endif</td>
                    <td class="num">{{ $doc::quantity($item->qty) }} {{ \App\Models\Product::unitLabel($item->unit) }}</td>
                    <td class="num">{{ $doc::money($item->unit_price) }}</td>
                    <td class="num">{{ (float) $item->vat_rate }}%</td>
                    <td class="num">{{ $doc::money($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="d-keep">
        <table style="margin-top: 8px">
            <tr>
                <td style="width: 45%"></td>
                <td>
                    <table class="d-tot">
                        <tr class="grand"><td>{{ __('purchasing.document.total') }}</td><td class="num">{{ $doc::money($purchaseOrder->total) }} {{ __('offer_document.currency') }}</td></tr>
                        @foreach ($vatByRate as $rate => $vat)
                            <tr><td>{{ __('offer_document.vat_line', ['rate' => $rate]) }}</td><td class="num">{{ $doc::money($vat) }} {{ __('offer_document.currency') }}</td></tr>
                        @endforeach
                    </table>
                </td>
            </tr>
        </table>

        <table class="d-terms" style="margin-top: 16px">
            <tr><td class="k">{{ __('purchasing.document.expected') }}</td><td>{{ $purchaseOrder->expected_at?->format('d.m.Y') ?? '—' }}</td></tr>
            <tr><td class="k">{{ __('purchasing.document.deliver_to') }}</td><td>{{ collect([$purchaseOrder->warehouse?->name, $purchaseOrder->warehouse?->address ?? $company->get('address')])->filter()->implode(', ') }}</td></tr>
        </table>

        <table class="d-sign" style="margin-top: 26px">
            <tr>
                <td style="width: 50%; padding-right: 16px"><div class="d-lbl">{{ __('purchasing.document.buyer') }}</div><div style="border-bottom: 1px solid #9ca3af; height: 36px"></div><div style="margin-top: 4px">{{ $company->get('director_name') }}</div></td>
                <td style="width: 50%; padding-left: 16px"><div class="d-lbl">{{ __('purchasing.document.supplier') }}</div><div style="border-bottom: 1px solid #9ca3af; height: 36px"></div></td>
            </tr>
        </table>
    </div>
</div>
