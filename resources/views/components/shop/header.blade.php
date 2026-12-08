@props(['storefront'])
{{-- Shop header (S4b, user 2026-11-03): the desktop top bar (service/company links + UZ/RU/EN), then ONE compact row:
     logo, Katalog (icon + word), search, and icon buttons "Get a quote" (opens the commercial-offer modal, S5), Call
     (tel: link; the number is visible from 1280px, the working hours are in its tooltip), Quote List and Compare
     (count badges + sr-only counts, Alpine stores "quote" / "compare"), plus the Menu button below 901px. Icon buttons
     have no visible text: the name is sr-only text (or aria-label) and a tooltip (.tip, aria-hidden) shows it on hover /
     keyboard focus; Esc hides it (shop.js). Below 901px the row wraps: logo + Call + Quote List + Menu, then Katalog +
     search on their own line, which is the part that stays pinned while scrolling.
     Focus order follows the screen (S5): the phone top-line group (.hdr-acts-top: Call, Quote List, Menu) comes before
     Katalog + search in the source and is hidden from 901px; the desktop group (.hdr-acts-main) comes after the search
     and is hidden below 901px. x-ref searchRow = the header: the desktop Katalog drops down under its bottom edge
     (--cat-top). --}}
@php
    $quoteCount = app(\App\Services\Shop\QuoteList::class)->count();
    $phone = $storefront->phoneDisplay();
    $onQuotePage = \App\Services\Shop\ShopLocale::baseName(request()->route()?->getName()) === 'shop.quote';
@endphp
<div class="topbar">
    <div class="wrap">
        <nav aria-label="{{ __('shop.nav.label') }}">
            <a href="{{ route('shop.service') }}" data-shop-nav="service">{{ __('shop.nav.service') }}</a>
            <a href="{{ route('shop.custom') }}" data-shop-nav="custom">{{ __('shop.nav.custom') }}</a>
            {{-- S6: news, cases and the fixed pages; a page hidden (or untranslated) in this language is left out.
                 Career (user, 2026-12-08) follows the same rule. --}}
            @foreach (['delivery', 'about', 'cases', 'news', 'contacts', 'career'] as $item)
                @if ($href = $storefront->companyLink($item))
                    <a href="{{ $href }}" data-shop-nav="{{ $item }}">{{ __("shop.nav.{$item}") }}</a>
                @endif
            @endforeach
            <x-shop.dealer-link class="tb-accent" :label="__('shop.nav.dealer')" />
        </nav>
        <x-shop.lang-switch />
    </div>
</div>

<header class="hdr" x-ref="searchRow" data-shop-header>
    <div class="wrap hdr-in">
        <a class="logo" href="{{ route('shop.home') }}" aria-label="{{ __('shop.home_link') }}">
            <span class="logo-mark" aria-hidden="true"></span><span class="logo-word">MyLabel</span>
        </a>

        {{-- Phones (<901px): the top line's buttons, before Katalog + search in the focus order. --}}
        <div class="hdr-acts hdr-acts-top" data-shop-header-group="top">
            <a class="hdr-ic hdr-tel" href="tel:+{{ $storefront->phoneDigits() }}" aria-label="{{ __('shop.header.call', ['phone' => $phone]) }}" data-shop-header-call="top">
                <x-shop.icon name="phone" />
            </a>

            <a class="hdr-ic hdr-quote" href="{{ route('shop.quote') }}" data-shop-quote-link @if ($onQuotePage) aria-current="page" @endif>
                <x-shop.icon name="list" />
                <span class="count" data-quote-count @if ($quoteCount === 0) data-zero @endif :data-zero="$store.quote.count === 0"
                      x-text="$store.quote.count" aria-hidden="true">{{ $quoteCount }}</span>
                <span class="sr-only">{{ __('shop.quote.list') }}</span><span class="sr-only" x-text="$store.quote.itemsLabel()">{{ trans_choice('shop.quote_add.items_sr', $quoteCount, ['count' => $quoteCount]) }}</span>
            </a>

            <button type="button" class="btn btn-ghost hdr-menu" x-ref="menuButton"
                    @click="toggle('menu', $event)" :aria-expanded="isOpen('menu')" aria-expanded="false" aria-controls="shop-menu">
                <x-shop.icon name="menu" /><span>{{ __('shop.menu') }}</span>
            </button>
        </div>

        <div class="hdr-find">
            {{-- Opens/closes the Katalog mega menu (x-shop.layers); while it is open the icon turns into a close cross. --}}
            <button type="button" class="btn btn-dark hdr-cat" x-ref="catalogButton" data-shop-catalog-toggle @click="toggle('catalog', $event)"
                    :aria-expanded="isOpen('catalog')" aria-expanded="false" aria-controls="shop-catalog">
                <x-shop.icon name="grid" x-show="! isOpen('catalog')" /><x-shop.icon name="close" x-show="isOpen('catalog')" x-cloak /><span>{{ __('shop.catalog') }}</span>
            </button>
            <x-shop.search-box id="shop-search" />
        </div>

        {{-- From 901px: the row's icon buttons, after the search. --}}
        <div class="hdr-acts hdr-acts-main" data-shop-header-group="main">
            <button type="button" class="hdr-ic has-tip hdr-offer" aria-label="{{ __('shop.cta.offer') }}" aria-haspopup="dialog"
                    aria-controls="shop-offer-modal" data-shop-open="offer">
                <x-shop.icon name="doc" />
                <span class="tip" aria-hidden="true">{{ __('shop.cta.offer') }}</span>
            </button>

            <a class="hdr-ic has-tip hdr-tel" href="tel:+{{ $storefront->phoneDigits() }}" aria-label="{{ __('shop.header.call', ['phone' => $phone]) }}"
               aria-describedby="hdr-tip-hours" data-shop-header-call="main">
                <x-shop.icon name="phone" /><span class="hdr-tel-num" aria-hidden="true">{{ $phone }}</span>
                <span class="tip" aria-hidden="true"><strong>{{ __('shop.header.call_tip') }}</strong><span id="hdr-tip-hours">{{ __('shop.hours') }}</span></span>
            </a>

            <a class="hdr-ic has-tip hdr-quote" href="{{ route('shop.quote') }}" data-shop-quote-link @if ($onQuotePage) aria-current="page" @endif>
                <x-shop.icon name="list" />
                <span class="count" data-quote-count @if ($quoteCount === 0) data-zero @endif :data-zero="$store.quote.count === 0"
                      x-text="$store.quote.count" aria-hidden="true">{{ $quoteCount }}</span>
                <span class="sr-only">{{ __('shop.quote.list') }}</span><span class="sr-only" x-text="$store.quote.itemsLabel()">{{ trans_choice('shop.quote_add.items_sr', $quoteCount, ['count' => $quoteCount]) }}</span>
                <span class="tip" aria-hidden="true">{{ __('shop.quote.list') }}</span>
            </a>

            <a class="hdr-ic has-tip hdr-cmp" href="{{ route('shop.compare') }}" :href="$store.compare.url()" data-shop-compare-link>
                <x-shop.icon name="compare" />
                <span class="count" data-compare-count data-zero :data-zero="$store.compare.items.length === 0"
                      x-text="$store.compare.items.length" aria-hidden="true">0</span>
                <span class="sr-only">{{ __('shop.compare') }}</span><span class="sr-only" x-text="$store.compare.countLabel()"></span>
                <span class="tip" aria-hidden="true">{{ __('shop.compare') }}</span>
            </a>
        </div>
    </div>
</header>
