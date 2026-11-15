@props(['label' => __('shop.language')])
{{-- UZ/RU/EN: links to this same page in each language (per-language URLs, ShopLocale::alternates(); the query string
     is kept). A click also remembers the pick in the shop_locale cookie (resources/js/shop.js), which the "other
     language" bar reads. --}}
@php($alternates = array_merge(\App\Services\Shop\ShopLocale::alternates(request(), withQuery: true), request()->attributes->get('shop.locale_fallbacks', [])))
{{-- S6 (QA D3): a post or page missing in a language sends that language to its list or home (request attribute
     "shop.locale_fallbacks", set by the page), never to a 404. --}}
<div {{ $attributes->merge(['class' => 'lang']) }} role="group" aria-label="{{ $label }}">
    @foreach (config('crm.locales') as $locale)
        <a href="{{ $alternates[$locale] ?? \App\Services\Shop\ShopLocale::url('shop.home', [], $locale) }}" lang="{{ $locale }}" hreflang="{{ $locale }}" data-shop-locale="{{ $locale }}"
           aria-current="{{ app()->getLocale() === $locale ? 'true' : 'false' }}" title="{{ config('crm.locale_names')[$locale] ?? $locale }}">{{ strtoupper($locale) }}</a>
    @endforeach
</div>
