<!DOCTYPE html>
{{-- Public storefront layout (/). Loads only the shop bundle (resources/css/shop.css, resources/js/shop.js), never the
     CRM's. data-theme is the shop.theme setting (Storefront::theme(); unknown → mylabel). The page language is the
     URL's (ShopLocale); a visitor who prefers another language gets a dismissible bar, never a redirect. data-quote
     seeds the Alpine store "quote" (Quote List count + product ids, S4); <livewire:shop.quote-hub> stores "Add to
     quote" clicks and shows the toast and the phone Quote List bar (off on the quote flow and product pages). --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@inject('quoteList', 'App\Services\Shop\QuoteList')
@php
    $suggestedLocale = \App\Services\Shop\ShopLocale::suggestedLocale(request());
    // A post or page missing in the suggested language links to that language's list or home (S6, QA D3).
    $suggestedUrl = $suggestedLocale !== null
        ? (request()->attributes->get('shop.locale_fallbacks', [])[$suggestedLocale] ?? \App\Services\Shop\ShopLocale::alternates(request(), withQuery: true)[$suggestedLocale] ?? null)
        : null;
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ $storefront->theme() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    {{-- The brand is appended once: a title that already ends with it (e.g. a staff-typed SEO title) is kept as is. --}}
    <title>{{ isset($title) ? (\Illuminate\Support\Str::endsWith(mb_strtolower(rtrim((string) $title)), 'mylabel') ? $title : $title.' — MyLabel') : __('shop.meta.title') }}</title>
    @include('partials.shop-seo')
    {{-- Before first paint: a dismissed "other language" bar stays hidden (no flash). --}}
    <script>try { if (localStorage.getItem('shop-lang-bar-dismissed')) { document.documentElement.dataset.langBar = 'off'; } } catch (e) {}</script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@400;700&display=swap" rel="stylesheet">
    @vite(['resources/css/shop.css', 'resources/js/shop.js'])
</head>
<body x-data="shopShell" @keydown.window="onKeydown($event)" @focusin.window="onFocusIn($event)" @click.window="onWindowClick($event)"
      @scroll.window.passive="onWindowScroll()" :class="locksScroll() && 'overflow-hidden'"
      data-compare-url="{{ route('shop.compare') }}" data-compare-max="{{ \App\Livewire\Shop\Compare::MAX }}"
      data-quote="{{ json_encode(['count' => $quoteList->count(), 'ids' => $quoteList->productIds()]) }}"
      data-quote-strings="{{ json_encode(['count' => trans('shop.quote_add.count_forms'), 'items' => trans('shop.quote_add.items_forms')], JSON_UNESCAPED_UNICODE) }}"
      @if (in_array(\App\Services\Shop\ShopLocale::baseName(request()->route()?->getName()), ['shop.quote', 'shop.quote.request', 'shop.quote.sent', 'shop.product'], true)) data-quote-bar-off @endif>
<x-shop.icon-sprite />
<a href="#main" class="skip">{{ __('shop.skip_link') }}</a>

@if ($suggestedUrl !== null)
    <div class="lang-bar" lang="{{ $suggestedLocale }}" data-lang-bar x-data="{ shown: true }" x-show="shown">
        <div class="wrap">
            <a href="{{ $suggestedUrl }}" hreflang="{{ $suggestedLocale }}" data-shop-locale="{{ $suggestedLocale }}">{{ trans('shop.lang_bar.link', [], $suggestedLocale) }}</a>
            <button type="button" class="icon-btn" aria-label="{{ trans('shop.lang_bar.dismiss', [], $suggestedLocale) }}"
                    @click="shown = false; try { localStorage.setItem('shop-lang-bar-dismissed', '1') } catch (e) {}">
                <x-shop.icon name="close" />
            </button>
        </div>
    </div>
@endif

@if ($previewTheme = $storefront->themePreview())
    {{-- Staff-only theme preview (S6, CRM → Website → Appearance): never stored, visitors never see it. --}}
    <div class="preview-bar" role="status" data-shop-theme-preview="{{ $previewTheme }}">
        <div class="wrap">
            <span>{{ __('site.theme_preview.bar', ['theme' => __("cms.appearance.themes.{$previewTheme}.name")]) }}</span>
            <a href="{{ request()->fullUrlWithoutQuery('theme_preview') }}">{{ __('site.theme_preview.close') }}</a>
        </div>
    </div>
@endif

<x-shop.header :storefront="$storefront" />

<main id="main" tabindex="-1">
    {{ $slot }}
</main>

<x-shop.footer :storefront="$storefront" />
<x-shop.layers :storefront="$storefront" />
<x-shop.form-layers />
<x-shop.compare-layer />
<livewire:shop.quote-hub />
</body>
</html>
