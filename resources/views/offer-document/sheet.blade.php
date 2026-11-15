{{--
    The customer-facing commercial offer, as one A4 document: the same markup for the public page (desktop), the
    browser print view and dompdf. Tables only (see styles.blade.php). Data: App\Services\Documents\OfferDocument::data().
    $preview (template editor) shows empty required texts as red placeholders instead of leaving them out.
--}}
@php($preview = $preview ?? false)
@php($doc = \App\Services\Documents\OfferDocument::class)
@php($missing = fn (string $label) => $preview ? '<span class="d-missing">'.e($label).'</span>' : '')
@php($showDiscount = $columns['discount'] && $discount > 0)
<div class="ofd">
    @if ($watermark)
        <div class="d-watermark">{{ $watermark }}</div>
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

    <table>
        <tr>
            <td>
                <div class="d-h1" style="color: {{ $accent }}">{{ $texts['title'] }}</div>
                <div class="d-sub">{{ __('offer_document.number') }} <b>{{ $offer->number }}</b>@if ($date) {{ __('offer_document.dated', ['date' => $date]) }}@endif</div>
            </td>
            @if ($columns['validity'] && $validUntil)
                <td style="text-align: right; width: 34%">
                    <span class="d-valid" style="border-color: {{ $accent }}">{{ __('offer_document.valid_until') }}<br><b style="font-size: 12.5px">{{ $validUntil }}</b></span>
                </td>
            @endif
        </tr>
    </table>

    <table class="d-party" style="margin-top: 14px">
        <tr>
            <td>
                <div class="d-lbl">{{ __('offer_document.supplier') }}</div>
                <b>{{ $company->get('legal_name') }}</b><br>
                @if ($company->get('address')){{ $company->get('address') }}<br>@endif
                @if ($company->get('tax_id')){{ __('offer_document.tin') }}: {{ $company->get('tax_id') }}@if ($company->get('vat_code')) · {{ __('offer_document.vat_code') }}: {{ $company->get('vat_code') }}@endif<br>@endif
                @if ($company->get('bank_name')){{ __('offer_document.bank') }}: {{ $company->get('bank_name') }}@if ($company->get('bank_mfo')), {{ __('offer_document.mfo') }} {{ $company->get('bank_mfo') }}@endif<br>@endif
                @if ($company->get('bank_account')){{ __('offer_document.account') }}: {{ $company->get('bank_account') }}<br>@endif
                @if ($company->get('oked')){{ __('offer_document.oked') }}: {{ $company->get('oked') }}@endif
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

    @if ($texts['intro'])
        <p class="d-text">{{ $texts['intro'] }}</p>
    @else
        <div style="height: 12px"></div>
    @endif

    @include('offer-document.lines-table', ['cols' => $lineColumns])

    <div class="d-keep">
        <table style="margin-top: 8px">
            <tr>
                <td style="width: 45%"></td>
                <td>
                    <table class="d-tot">
                        @if ($showDiscount)
                            <tr><td>{{ __('offer_document.gross') }}</td><td class="num">{{ $doc::money($gross) }} {{ __('offer_document.currency') }}</td></tr>
                            <tr><td>{{ __('offer_document.discount') }}</td><td class="num">−{{ $doc::money($discount) }} {{ __('offer_document.currency') }}</td></tr>
                        @endif
                        <tr class="grand">
                            <td style="border-color: {{ $accent }}; color: {{ $accent }}">{{ __('offer_document.total') }}</td>
                            <td class="num" style="border-color: {{ $accent }}; color: {{ $accent }}">{{ $doc::money($total) }} {{ __('offer_document.currency') }}</td>
                        </tr>
                        @foreach ($vatByRate as $rate => $vat)
                            <tr><td>{{ __('offer_document.vat_line', ['rate' => $rate]) }}</td><td class="num">{{ $doc::money($vat) }} {{ __('offer_document.currency') }}</td></tr>
                        @endforeach
                    </table>
                </td>
            </tr>
        </table>

        @php($terms = collect(['payment_terms', 'delivery', 'warranty'])->filter(fn ($field) => $texts[$field] !== null || ($preview && $field === 'payment_terms')))
        @if ($terms->isNotEmpty())
            <table class="d-terms" style="margin-top: 16px">
                @foreach ($terms as $field)
                    <tr>
                        <td class="k">{{ __("offer_document.terms.{$field}") }}</td>
                        <td>@if ($texts[$field] !== null){{ $texts[$field] }}@else{!! $missing(__("offer_document.terms.{$field}")) !!}@endif</td>
                    </tr>
                @endforeach
            </table>
        @endif

        @if ($columns['manager'] && $managerName)
            <p style="margin: 12px 0 0">{{ __('offer_document.manager') }}: <b>{{ $managerName }}</b>{{ $managerPhone ? ', '.\App\Services\Settings\CompanyDetails::formatPhone($managerPhone) : '' }}{{ $managerEmail ? ', '.$managerEmail : '' }}</p>
        @endif

        <table class="d-sign" style="margin-top: 22px">
            <tr>
                <td style="width: 26%; padding-bottom: 6px">@if ($texts['position']){{ $texts['position'] }}@else{!! $missing('—') !!}@endif</td>
                <td style="width: 32%; border-bottom: 1px solid #9ca3af; text-align: center; height: 46px">
                    @if ($signature)<img class="sig" src="{{ $signature }}" alt="">@endif
                </td>
                <td style="padding: 0 0 6px 10px">{{ $signatory ?? $company->get('director_name') }}</td>
                <td style="width: 100px; text-align: right">
                    @if ($stamp)<img class="stamp" src="{{ $stamp }}" alt="">@endif
                </td>
            </tr>
        </table>
    </div>

    @unless ($forPdf)
        @if ($texts['footer'])
            <div class="d-foot">{{ $texts['footer'] }}</div>
        @endif
    @endunless
</div>
