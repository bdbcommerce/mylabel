@props(['price', 'unit' => null, 'from' => false])
{{-- Shop price (user, 2026-10-24): every visitor sees the Client price, always labelled an estimate incl. VAT; the
     final price is in the commercial offer. A product with no price says "price on request". A product sold per month
     (unit "month", e.g. SaaS) shows "/ month" after the amount. $from (S3): a calculable SaaS product, whose price is
     the "from" price of its calculator (ProductCards `saas`): "from 286 000 soʻm / oy". The amount never breaks; " / month"
     wraps to its own line when the card is too narrow ("from UZS 590 000 / month" at 320-360px). --}}
<div {{ $attributes->class('price') }}>
    @if ($price !== null)
        @php($amount = number_format((float) $price, 0, '.', "\u{00A0}"))
        <span class="price-val"><span class="price-amt" data-shop-price>{{ $from ? __('shop.price.from', ['amount' => $amount]) : __('shop.money', ['amount' => $amount]) }}</span>@if ($unit === 'month' || $from)<span class="price-per">{{ __('shop.price.per_month') }}</span>@endif</span>
        <span class="price-note">{{ __('shop.price.estimate') }}</span>
    @else
        <span class="price-val price-val-ask">{{ __('shop.price.on_request') }}</span>
        <span class="price-note">{{ __('shop.price.on_request_note') }}</span>
    @endif
</div>
