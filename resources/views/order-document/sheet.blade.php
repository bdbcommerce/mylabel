{{--
    The customer-facing order, as one A4 document: the same markup for the browser print view and dompdf (tables only,
    see offer-document/styles). Data: App\Services\Documents\OrderDocument::data(). Rendered in the order's language,
    with the accent, logo and line columns of its template (see OrderDocument).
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

    <div class="d-h1" style="color: {{ $accent }}">{{ __('order_document.title', ['number' => $order->number, 'date' => $date]) }}</div>
    @if ($contractLine)
        <div class="d-sub" data-contract-line><b>{{ $contractLine }}</b></div>
    @endif

    <table class="d-party" style="margin-top: 14px">
        <tr>
            <td>
                <div class="d-lbl">{{ __('offer_document.supplier') }}</div>
                <b>{{ $company->get('legal_name') }}</b><br>
                @if ($company->get('address')){{ $company->get('address') }}<br>@endif
                @if ($company->get('tax_id')){{ __('offer_document.tin') }}: {{ $company->get('tax_id') }}@if ($company->get('vat_code')) · {{ __('offer_document.vat_code') }}: {{ $company->get('vat_code') }}@endif<br>@endif
                @if ($company->get('bank_name')){{ __('offer_document.bank') }}: {{ $company->get('bank_name') }}@if ($company->get('bank_mfo')), {{ __('offer_document.mfo') }} {{ $company->get('bank_mfo') }}@endif<br>@endif
                @if ($company->get('bank_account')){{ __('offer_document.account') }}: {{ $company->get('bank_account') }}@endif
            </td>
            <td>
                <div class="d-lbl">{{ __('offer_document.buyer') }}</div>
                <b>{{ $client?->legal_name }}</b><br>
                @if ($client?->tax_id){{ __('offer_document.tin') }}: {{ $client->tax_id }}<br>@endif
                @if ($contact){{ __('offer_document.contact') }}: {{ $contact->name }}<br>@endif
                @if ($contact?->phone){{ __('offer_document.tel') }} {{ \App\Services\Settings\CompanyDetails::formatPhone($contact->phone) }}@endif
            </td>
        </tr>
    </table>

    <div style="height: 12px"></div>

    @include('offer-document.lines-table', ['cols' => $lineColumns])

    <div class="d-keep">
        <table style="margin-top: 8px">
            <tr>
                <td style="width: 45%"></td>
                <td>
                    <table class="d-tot">
                        @if ($showDiscount && $discount > 0)
                            <tr><td>{{ __('offer_document.gross') }}</td><td class="num">{{ $doc::money($gross) }} {{ __('offer_document.currency') }}</td></tr>
                            <tr><td>{{ __('offer_document.discount') }}</td><td class="num">−{{ $doc::money($discount) }} {{ __('offer_document.currency') }}</td></tr>
                        @endif
                        <tr class="grand">
                            <td style="border-color: {{ $accent }}; color: {{ $accent }}">{{ __('order_document.total') }}</td>
                            <td class="num" style="border-color: {{ $accent }}; color: {{ $accent }}">{{ $doc::money($total) }} {{ __('offer_document.currency') }}</td>
                        </tr>
                        @foreach ($vatByRate as $rate => $vat)
                            <tr><td>{{ __('offer_document.vat_line', ['rate' => $rate]) }}</td><td class="num">{{ $doc::money($vat) }} {{ __('offer_document.currency') }}</td></tr>
                        @endforeach
                    </table>
                </td>
            </tr>
        </table>

        <table class="d-terms" style="margin-top: 16px">
            @if ($payment)
                <tr><td class="k">{{ __('order_document.payment') }}</td><td>{{ $payment }}</td></tr>
            @endif
            <tr><td class="k">{{ __('order_document.delivery_address') }}</td><td>{{ $delivery }}</td></tr>
        </table>

        <table class="d-sign" style="margin-top: 26px">
            <tr>
                <td style="width: 50%; padding-right: 16px">
                    <div class="d-lbl">{{ __('offer_document.supplier') }}</div>
                    <div style="border-bottom: 1px solid #9ca3af; height: 36px"></div>
                    <div style="margin-top: 4px">{{ $company->get('director_name') }}</div>
                </td>
                <td style="width: 50%; padding-left: 16px">
                    <div class="d-lbl">{{ __('offer_document.buyer') }}</div>
                    <div style="border-bottom: 1px solid #9ca3af; height: 36px"></div>
                    <div style="margin-top: 4px">{{ __('order_document.buyer_representative') }}</div>
                </td>
            </tr>
        </table>
    </div>
</div>
