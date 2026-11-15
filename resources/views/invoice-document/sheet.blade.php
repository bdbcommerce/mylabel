{{--
    The customer-facing invoice as one A4 document (S11 spec §3.4): the same markup for the browser print view and
    dompdf (tables only, see offer-document/styles). Data: App\Services\Documents\InvoiceDocument::data(), rendered in
    the invoice's language. Price and Amount are incl. VAT, plus VAT rate and amount per line.
--}}
@php($doc = \App\Services\Documents\OfferDocument::class)
<div class="ofd">
    @if ($watermark)
        <div class="d-watermark" data-watermark>{{ $watermark }}</div>
    @endif

    <table>
        <tr>
            <td style="width: 46%">
                @if ($logo)
                    <img class="d-logo" src="{{ $logo }}" alt="">
                @else
                    <span class="d-brand" style="color: {{ $accent }}">{{ $company->brandName() }}</span>
                @endif
            </td>
            <td class="d-co">
                <b>{{ $company->get('legal_name') }}</b><br>
                @if ($company->get('phone')){{ __('offer_document.tel') }} {{ \App\Services\Settings\CompanyDetails::formatPhone($company->get('phone')) }}<br>@endif
                {{ collect([$company->get('email'), $company->get('website')])->filter()->implode(' · ') }}
            </td>
        </tr>
    </table>
    <div class="d-rule" style="border-top-color: {{ $accent }}"></div>

    <div class="d-h1" style="color: {{ $accent }}" data-invoice-title>{{ __('invoice_document.title', ['number' => $invoice->number, 'date' => $date]) }}</div>
    <div class="d-sub" data-due-line><b>{{ __('invoice_document.due', ['date' => $dueDate]) }}</b></div>

    <table class="d-party" style="margin-top: 14px">
        <tr>
            <td>
                <div class="d-lbl">{{ __('offer_document.supplier') }}</div>
                <b>{{ $company->get('legal_name') }}</b><br>
                @if ($company->get('address')){{ $company->get('address') }}<br>@endif
                @if ($company->get('tax_id')){{ __('offer_document.tin') }}: {{ $company->get('tax_id') }}@if ($company->get('vat_code')) · {{ __('offer_document.vat_code') }}: {{ $company->get('vat_code') }}@endif<br>@endif
                @if ($company->get('bank_name')){{ __('offer_document.bank') }}: {{ $company->get('bank_name') }}@if ($company->get('bank_mfo')), {{ __('offer_document.mfo') }} {{ $company->get('bank_mfo') }}@endif<br>@endif
                @if ($company->get('bank_account')){{ __('offer_document.account') }}: <span data-bank-account>{{ $company->get('bank_account') }}</span>@endif
            </td>
            <td>
                <div class="d-lbl">{{ __('offer_document.buyer') }}</div>
                <b>{{ $client?->legal_name }}</b><br>
                @if ($client?->tax_id){{ __('offer_document.tin') }}: {{ $client->tax_id }}<br>@endif
                @if ($clientAddress){{ $clientAddress }}@endif
            </td>
        </tr>
    </table>

    <table class="d-terms" style="margin-top: 12px" data-basis>
        <tr><td class="k">{{ __('invoice_document.basis') }}</td><td>
            @if ($contractLine)<span data-contract-line>{{ $contractLine }}</span><br>@endif
            @if ($orderLine){{ $orderLine }}<br>@endif
            @if ($basisLine)<span data-basis-line>{{ $basisLine }}</span>@endif
        </td></tr>
    </table>

    <div style="height: 12px"></div>

    <table class="d-lines" data-line-columns="{{ $showSku ? 'n,sku,name,unit,qty,price,vat_rate,vat,sum' : 'n,name,unit,qty,price,vat_rate,vat,sum' }}">
        <thead>
            <tr>
                <th style="background: {{ $accent }}">{{ __('offer_document.columns.n') }}</th>
                @if ($showSku)<th style="background: {{ $accent }}">{{ __('offer_document.columns.sku') }}</th>@endif
                <th style="background: {{ $accent }}">{{ __('offer_document.columns.name') }}</th>
                <th style="background: {{ $accent }}">{{ __('offer_document.columns.unit') }}</th>
                <th style="background: {{ $accent }}" class="num">{{ __('offer_document.columns.qty') }}</th>
                <th style="background: {{ $accent }}" class="num">{{ __('invoice_document.columns.price') }}</th>
                <th style="background: {{ $accent }}" class="num">{{ __('invoice_document.columns.vat_rate') }}</th>
                <th style="background: {{ $accent }}" class="num">{{ __('invoice_document.columns.vat') }}</th>
                <th style="background: {{ $accent }}" class="num">{{ __('invoice_document.columns.sum') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $index => $item)
                <tr @class(['z' => $index % 2 === 1])>
                    <td style="width: 18px">{{ $index + 1 }}</td>
                    @if ($showSku)<td>{{ $item->sku }}</td>@endif
                    <td>{{ $item->name }}</td>
                    <td>{{ $doc::unit($item->unit) }}</td>
                    <td class="num">{{ $doc::quantity($item->qty) }}</td>
                    <td class="num">{{ $doc::money($item->unit_price) }}</td>
                    <td class="num">{{ (float) $item->vat_rate }}%</td>
                    <td class="num">{{ $doc::money($item->vat_amount) }}</td>
                    <td class="num"><b>{{ $doc::money($item->line_total) }}</b></td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="d-keep">
        <table style="margin-top: 8px">
            <tr>
                <td style="width: 45%"></td>
                <td>
                    <table class="d-tot" data-invoice-totals>
                        <tr><td>{{ __('invoice_document.total_excl') }}</td><td class="num">{{ $doc::money($invoice->subtotal) }} {{ __('offer_document.currency') }}</td></tr>
                        @foreach ($vatByRate as $rate => $vat)
                            <tr><td>{{ __('offer_document.vat_line', ['rate' => $rate]) }}</td><td class="num">{{ $doc::money($vat) }} {{ __('offer_document.currency') }}</td></tr>
                        @endforeach
                        <tr class="grand">
                            <td style="border-color: {{ $accent }}; color: {{ $accent }}">{{ __('invoice_document.total') }}</td>
                            <td class="num" style="border-color: {{ $accent }}; color: {{ $accent }}">{{ $doc::money($invoice->total) }} {{ __('offer_document.currency') }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        <table class="d-sign" style="margin-top: 26px">
            <tr>
                <td style="width: 50%; padding-right: 16px">
                    <div class="d-lbl">{{ __('invoice_document.director') }}</div>
                    <div style="border-bottom: 1px solid #9ca3af; height: 36px"></div>
                    <div style="margin-top: 4px">{{ $company->get('director_name') }}</div>
                </td>
                <td style="width: 50%; padding-left: 16px">
                    <div class="d-lbl">{{ __('invoice_document.accountant') }}</div>
                    <div style="border-bottom: 1px solid #9ca3af; height: 36px"></div>
                </td>
            </tr>
        </table>
    </div>
</div>
