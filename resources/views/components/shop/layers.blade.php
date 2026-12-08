@props(['storefront'])
{{-- The two shell layers, driven by Alpine shopShell (resources/js/shop.js): the mobile menu drawer (a modal dialog)
     and the Katalog mega menu (below). --}}

<div class="layer" id="shop-menu" data-shop-layer="menu" x-show="isOpen('menu')" x-cloak
     role="dialog" aria-modal="true" aria-labelledby="shop-menu-title">
    <button type="button" class="layer-backdrop" tabindex="-1" aria-label="{{ __('shop.close') }}" @click="close()"></button>
    <div class="drawer">
        <div class="drawer-head">
            <h2 id="shop-menu-title">{{ __('shop.menu') }}</h2>
            <button type="button" class="icon-btn" aria-label="{{ __('shop.menu_close') }}" @click="close()"><x-shop.icon name="close" /></button>
        </div>
        <div class="drawer-body">
            <div class="mb-3.5">
                <p class="caption mb-1.5">{{ __('shop.language') }}</p>
                <x-shop.lang-switch />
            </div>
            <ul class="menu-list">
                <li><button type="button" @click="open('catalog', $refs.menuButton)">
                    <span>{{ __('shop.catalog') }}</span><x-shop.icon name="right" /></button></li>
                <li><a href="{{ route('shop.quote') }}" data-shop-menu-quote><span>{{ __('shop.quote.list') }}</span><span class="pill pill-muted" x-text="$store.quote.count">{{ app(\App\Services\Shop\QuoteList::class)->count() }}</span></a></li>
                <li><a href="{{ route('shop.compare') }}" :href="$store.compare.url()"><span>{{ __('shop.compare') }}</span><span class="pill pill-muted" x-text="$store.compare.items.length">0</span></a></li>
                <li><a href="{{ route('shop.custom') }}" data-shop-nav="custom"><span>{{ __('shop.nav.custom') }}</span><x-shop.icon name="right" /></a></li>
                <li><a href="{{ route('shop.service') }}" data-shop-nav="service"><span>{{ __('shop.nav.service') }}</span><x-shop.icon name="right" /></a></li>
                <li><x-shop.dealer-link :label="__('shop.nav.dealer')"><x-shop.icon name="right" /></x-shop.dealer-link></li>
                @foreach (['cases', 'news', 'about', 'delivery', 'contacts', 'career'] as $item)
                    @if ($href = $storefront->companyLink($item))
                        <li><a href="{{ $href }}" data-shop-nav="{{ $item }}"><span>{{ __("shop.nav.{$item}") }}</span><x-shop.icon name="right" /></a></li>
                    @endif
                @endforeach
            </ul>
            <a class="menu-tel" href="tel:+{{ $storefront->phoneDigits() }}">{{ $storefront->phoneDisplay() }}</a>
            <p class="caption mb-3.5">{{ __('shop.hours') }}</p>
            <div class="grid gap-2.5">
                <button type="button" class="btn btn-primary btn-block" aria-haspopup="dialog" aria-controls="shop-offer-modal" data-shop-open="offer">{{ __('shop.cta.offer') }}</button>
                <button type="button" class="btn btn-secondary btn-block" aria-haspopup="dialog" aria-controls="shop-callback-modal" data-shop-open="callback">{{ __('shop.cta.call') }}</button>
            </div>
        </div>
    </div>
</div>

{{-- Katalog mega menu (mockup .claude/web/shop.html, "Katalog" layer). One structure, two layouts (shopShell
     isDesktop = min-width 1024px):
     - desktop: a non-modal disclosure under the header. Left: the groups (roving tabindex, ↑/↓/Home/End, → into
       the panel, hover with an intent delay); right: the group's panel (sub-categories, "Hammasi", brands, promo).
     - below 1024px: a full-screen modal dialog with a two-level drill-down (groups → one group's panel + Back).
     Sub-categories with no active products are hidden; a group with none is shown muted ("none yet") and its panel
     says so with the shop phone. --}}
@php($groups = $storefront->catalogMenu())
<div class="layer catalog-panel" id="shop-catalog" data-shop-layer="catalog" x-show="isOpen('catalog')" x-cloak
     :class="megaDrilled && 'is-drilled'"
     role="dialog" aria-modal="true" :role="isDesktop ? null : 'dialog'" :aria-modal="isDesktop ? null : 'true'"
     aria-labelledby="shop-catalog-title">
    <button type="button" class="layer-backdrop" tabindex="-1" aria-label="{{ __('shop.close') }}" @click="close()"></button>
    <div class="drawer mega">
        <div class="drawer-head mega-head">
            <button type="button" class="btn btn-ghost mega-back" x-show="megaDrilled" @click="megaBack()">
                <x-shop.icon name="left" /><span aria-hidden="true">{{ __('shop.mega.back') }}</span><span class="sr-only">{{ __('shop.mega.back_label') }}</span>
            </button>
            <h2 id="shop-catalog-title" x-show="! megaDrilled">{{ __('shop.catalog') }}</h2>
            <button type="button" class="btn btn-ghost mega-close" @click="close()">
                <x-shop.icon name="close" /><span aria-hidden="true">{{ __('shop.close') }}</span><span class="sr-only">{{ __('shop.catalog_close') }}</span>
            </button>
        </div>

        <nav class="mega-body" aria-labelledby="shop-catalog-title" data-shop-catalog-menu>
            @if ($groups === [])
                <p class="muted p-4">{{ __('shop.home.empty') }}</p>
            @else
                <ul class="mega-groups" aria-label="{{ __('shop.mega.groups') }}"
                    @pointermove="megaTrackPointer($event)" @pointerleave="megaPointerLeave()">
                    @foreach ($groups as $index => $group)
                        <li>
                            <button type="button" @class(['mega-group', 'is-empty' => $group['count'] === 0])
                                    id="shop-mg-{{ $group['id'] }}" data-mega-group="{{ $index }}"
                                    aria-controls="shop-mp-{{ $group['id'] }}" aria-expanded="false"
                                    :aria-expanded="megaActive === {{ $index }} && (isDesktop || megaDrilled)" :class="megaActive === {{ $index }} && 'is-active'"
                                    :tabindex="isDesktop && megaActive !== {{ $index }} ? -1 : 0"
                                    @click="megaChoose({{ $index }}, $event)" @focus="megaFocusGroup({{ $index }})"
                                    @pointerenter="megaPointerEnter({{ $index }}, $event)" @keydown="megaGroupKeydown($event, {{ $index }})">
                                <span class="ic-wrap"><x-shop.icon :name="$group['icon'] ?? 'box'" /></span>
                                <span class="mega-group-name">{{ $group['name'] }}</span>
                                @if ($group['count'] > 0)
                                    <span class="mega-count" aria-hidden="true">{{ $group['count'] }}</span>
                                    <span class="sr-only">, {{ trans_choice('shop.products_count', $group['count']) }}</span>
                                @else
                                    <span class="mega-count">{{ __('shop.mega.empty_short') }}</span>
                                @endif
                                <x-shop.icon name="right" class="ic ic-sm mega-chev" />
                            </button>
                        </li>
                    @endforeach
                </ul>

                <div class="mega-panels" @pointerenter="megaCancelHover()" @keydown="megaPanelKeydown($event)">
                    @foreach ($groups as $index => $group)
                        @php($children = array_values(array_filter($group['children'], fn (array $child): bool => $child['count'] > 0)))
                        <section class="mega-panel" id="shop-mp-{{ $group['id'] }}" data-mega-panel="{{ $index }}"
                                 aria-labelledby="shop-mp-{{ $group['id'] }}-title" @if ($index !== 0) style="display: none" @endif
                                 x-show="megaActive === {{ $index }}">
                            <div class="mega-panel-head">
                                <h3 id="shop-mp-{{ $group['id'] }}-title" tabindex="-1">{{ $group['name'] }}</h3>
                                @if ($group['count'] > 0)
                                    <a class="btn btn-secondary mega-all" href="{{ route('shop.category', $group['slug']) }}">
                                        <span aria-hidden="true">{{ __('shop.catalog_all') }}</span><span class="sr-only">{{ __('shop.mega.all_in_group', ['name' => $group['name']]) }}</span>
                                        <span class="mega-count" aria-hidden="true">{{ $group['count'] }}</span><span class="sr-only">, {{ trans_choice('shop.products_count', $group['count']) }}</span>
                                        <x-shop.icon name="right" class="ic ic-sm" />
                                    </a>
                                @endif
                            </div>

                            @if ($group['count'] === 0)
                                <div class="mega-empty">
                                    <p>{{ __('shop.mega.empty') }}</p>
                                    <a class="menu-tel" href="tel:+{{ $storefront->phoneDigits() }}">{{ $storefront->phoneDisplay() }}</a>
                                </div>
                            @else
                                <div class="mega-panel-grid">
                                    @if ($children !== [])
                                        <div>
                                            <h4 class="mega-label">{{ __('shop.mega.types') }}</h4>
                                            <ul class="mega-subs">
                                                @foreach ($children as $child)
                                                    <li><a href="{{ route('shop.category', $child['slug']) }}">
                                                        <span>{{ $child['name'] }}</span>
                                                        <span class="mega-count" aria-hidden="true">{{ $child['count'] }}</span><span class="sr-only">, {{ trans_choice('shop.products_count', $child['count']) }}</span>
                                                    </a></li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif

                                    @if ($group['brands'] !== [] || $group['promo'])
                                        <div class="mega-aside">
                                            @if ($group['brands'] !== [])
                                                <div>
                                                    <h4 class="mega-label">{{ __('shop.mega.brands') }}</h4>
                                                    <ul class="mega-brands" data-mega-brands>
                                                        @foreach ($group['brands'] as $brand)
                                                            {{-- The brand page (S11c): all of the brand's products, not only this group's. --}}
                                                            <li><a href="{{ route('shop.brand', $brand['slug']) }}">
                                                                {{ $brand['name'] }}<span class="sr-only">: {{ __('shop.brand.all_products') }}</span>
                                                            </a></li>
                                                        @endforeach
                                                    </ul>
                                                </div>
                                            @endif

                                            @if ($group['promo'])
                                                <div class="mega-promo" data-mega-promo="{{ $group['promo'] }}">
                                                    <span class="ic-wrap"><x-shop.icon name="label" /></span>
                                                    <strong>{{ __("shop.mega.promos.{$group['promo']}.title") }}</strong>
                                                    <p>{{ __("shop.mega.promos.{$group['promo']}.text") }}</p>
                                                    <a class="mega-promo-cta" href="{{ route('shop.custom') }}" data-shop-nav="custom">{{ __("shop.mega.promos.{$group['promo']}.cta") }}</a>
                                                </div>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </section>
                    @endforeach
                </div>
            @endif
        </nav>
    </div>
</div>
