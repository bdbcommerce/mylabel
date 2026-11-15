@props(['label'])
{{-- "Become a dealer" (S5, user 2026-11-04): opens the Telegram Mini App registration with the start parameter "dealer"
     (Storefront::dealerUrl()), so the registration carries the "wants dealer/integrator prices" mark for the approver.
     Without a configured assistant bot it falls back to the call-back form, prefilled with the dealer request. --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@php($dealerUrl = $storefront->dealerUrl())
@if ($dealerUrl !== null)
    <a {{ $attributes }} href="{{ $dealerUrl }}" target="_blank" rel="noopener" data-shop-dealer-link>{{ $label }}{{ $slot }}<span class="sr-only"> {{ __('forms.dealer.opens_telegram') }}</span></a>
@else
    <a {{ $attributes }} href="#shop-callback-modal" role="button" aria-haspopup="dialog" data-shop-open="callback"
       data-shop-prefill="{{ __('forms.dealer.prefill') }}" data-shop-dealer-link="callback">{{ $label }}{{ $slot }}</a>
@endif
