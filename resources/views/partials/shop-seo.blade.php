{{-- Shop <head> SEO tags (layouts.shop). $seo comes from a page's ->layoutData(['seo' => [...]]):
     description, keywords, canonical, robots, og_type, og_image, json_ld (array), locales (hreflang limited to these). Pages without it get the shop's
     default description only. $title is the page title (without the " — MyLabel" suffix). --}}
@php
    $seo ??= [];
    $metaDescription = $seo['description'] ?? $description ?? __('shop.meta.description');
    $pageTitle = isset($title) ? $title.' — MyLabel' : __('shop.meta.title');
@endphp
<meta name="description" content="{{ $metaDescription }}">
@if (! empty($seo['keywords']))
    <meta name="keywords" content="{{ $seo['keywords'] }}">
@endif
@if (! empty($seo['robots']))
    <meta name="robots" content="{{ $seo['robots'] }}">
@endif
@if (! empty($seo['canonical']))
    <link rel="canonical" href="{{ $seo['canonical'] }}">
@endif
{{-- hreflang (per-language URLs): every indexable page in uz/ru/en, x-default = the default language. --}}
@unless (str_contains((string) ($seo['robots'] ?? ''), 'noindex'))
    @php($alternates = \App\Services\Shop\ShopLocale::alternates(request()))
    {{-- $seo['locales'] (S6 posts and pages): only the languages the page exists in. --}}
    @isset($seo['locales'])
        @php($alternates = array_intersect_key($alternates, array_flip($seo['locales'])))
    @endisset
    @foreach ($alternates as $alternateLocale => $alternateUrl)
        <link rel="alternate" hreflang="{{ $alternateLocale }}" href="{{ $alternateUrl }}">
    @endforeach
    @isset($alternates[\App\Services\Shop\ShopLocale::defaultLocale()])
        <link rel="alternate" hreflang="x-default" href="{{ $alternates[\App\Services\Shop\ShopLocale::defaultLocale()] }}">
    @endisset
@endunless
@if ($seo !== [])
    <meta property="og:site_name" content="MyLabel">
    <meta property="og:type" content="{{ $seo['og_type'] ?? 'website' }}">
    <meta property="og:title" content="{{ $pageTitle }}">
    <meta property="og:description" content="{{ $metaDescription }}">
    <meta property="og:locale" content="{{ str_replace('-', '_', app()->getLocale()) }}">
    @if (! empty($seo['canonical']))
        <meta property="og:url" content="{{ $seo['canonical'] }}">
    @endif
    @if (! empty($seo['og_image']))
        <meta property="og:image" content="{{ $seo['og_image'] }}">
        <meta name="twitter:card" content="summary_large_image">
    @endif
@endif
@if (! empty($seo['json_ld']))
    <script type="application/ld+json">{!! json_encode($seo['json_ld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endif
