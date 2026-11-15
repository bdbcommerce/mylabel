<div>
    @if ($slides->isNotEmpty())
        {{-- CRM → Website → Banners (S6): replaces the standard hero only when a slide is live in this language. --}}
        @include('livewire.shop.partials.hero-slider')
    @else
        <section class="hero dark" aria-labelledby="shop-home-title">
            <div class="wrap">
                <div class="eyebrow">{{ __('shop.home.eyebrow') }}</div>
                <h1 id="shop-home-title">{{ __('shop.home.title') }}</h1>
                <p class="lead">{{ __('shop.home.lead') }}</p>
            </div>
        </section>
    @endif

    {{-- "Find consumables for my printer" (mockup home finder): by model or by one label's size; both open the
         consumables finder with the answer in the URL. --}}
    <section class="finder-home" aria-labelledby="shop-home-finder" x-data="{ tab: 'model' }" data-shop-home-finder>
        <div class="wrap">
            <h2 id="shop-home-finder">{{ __('shop.finder.home_title') }}</h2>
            <p class="muted">{{ __('shop.finder.home_text') }}</p>
            <div class="tabs" role="tablist" aria-label="{{ __('shop.finder.tabs') }}">
                <button type="button" class="tab" role="tab" id="hf-tab-model" aria-controls="hf-panel-model" :aria-selected="tab === 'model' ? 'true' : 'false'" aria-selected="true"
                        :tabindex="tab === 'model' ? 0 : -1" @click="tab = 'model'" @keydown.right.prevent="tab = 'size'; $nextTick(() => $refs.sizeTab.focus())" @keydown.left.prevent="tab = 'size'; $nextTick(() => $refs.sizeTab.focus())" x-ref="modelTab">{{ __('shop.finder.tab_model') }}</button>
                <button type="button" class="tab" role="tab" id="hf-tab-size" aria-controls="hf-panel-size" :aria-selected="tab === 'size' ? 'true' : 'false'" aria-selected="false"
                        tabindex="-1" :tabindex="tab === 'size' ? 0 : -1" @click="tab = 'size'" @keydown.right.prevent="tab = 'model'; $nextTick(() => $refs.modelTab.focus())" @keydown.left.prevent="tab = 'model'; $nextTick(() => $refs.modelTab.focus())" x-ref="sizeTab">{{ __('shop.finder.tab_size') }}</button>
            </div>

            <div class="finder-panel" id="hf-panel-model" role="tabpanel" aria-labelledby="hf-tab-model" x-show="tab === 'model'">
                <x-shop.search-box id="shop-home-model" :models="true" class="search-box-page" name="model" :value="''" :action="route('shop.find')"
                                   :label="__('shop.finder.model_label')" :placeholder="__('shop.finder.model_placeholder')" :button="__('shop.finder.submit')"
                                   describedby="shop-home-model-hint" />
                <p class="caption mt-2 mb-0" id="shop-home-model-hint">{{ __('shop.finder.model_hint') }}</p>
                @if ($popular->isNotEmpty())
                    <div class="quick">
                        <span class="caption">{{ __('shop.finder.popular') }}</span>
                        @foreach ($popular as $printer)
                            <a class="chip" href="{{ route('shop.find', ['model' => $printer->name]) }}" wire:key="hf-pop-{{ $printer->id }}">{{ $printer->name }}</a>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="finder-panel" id="hf-panel-size" role="tabpanel" aria-labelledby="hf-tab-size" x-show="tab === 'size'" x-cloak>
                <form class="param-form" method="get" action="{{ route('shop.find.labels') }}" novalidate>
                    <div class="param-grid">
                        <div class="field">
                            <label for="hf-w">{{ __('shop.finder.label_width') }}</label>
                            <input class="input" id="hf-w" name="w" inputmode="decimal" autocomplete="off" placeholder="58" aria-describedby="hf-size-hint">
                        </div>
                        <div class="field">
                            <label for="hf-h">{{ __('shop.finder.label_height') }}</label>
                            <input class="input" id="hf-h" name="h" inputmode="decimal" autocomplete="off" placeholder="40" aria-describedby="hf-size-hint">
                        </div>
                        <div class="field">
                            <label for="hf-core">{{ __('shop.finder.core') }}</label>
                            <select class="input" id="hf-core" name="core">
                                <option value="">{{ __('shop.finder.any') }}</option>
                                @foreach ($cores as $core)
                                    <option value="{{ \App\Services\Shop\ProductSpecs::canonical($core, \App\Enums\AttributeType::Number) }}">{{ \App\Services\Shop\ProductSpecs::formatNumber($core) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="hf-printer">{{ __('shop.finder.printer') }}</label>
                            <select class="input" id="hf-printer" name="printer">
                                <option value="">{{ __('shop.finder.any_printer') }}</option>
                                @foreach ($printers as $printer)
                                    <option value="{{ $printer->slug }}">{{ $printer->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <p class="caption" id="hf-size-hint">{{ __('shop.finder.size_hint') }}</p>
                    <button type="submit" class="btn btn-primary">{{ __('shop.finder.submit') }}</button>
                </form>
            </div>
        </div>
    </section>

    {{-- Custom labels in the buyer's own size (S2): big banner with the full widget. --}}
    <div class="mt-8">
        <x-shop.label-widget variant="banner" id="lw-home" :cores="$cores" />
    </div>

    <section class="section on-bg" aria-labelledby="shop-home-catalog">
        <div class="wrap">
            <div class="sec-head"><h2 id="shop-home-catalog">{{ __('shop.home.catalog_heading') }}</h2></div>

            @if ($categories->isEmpty())
                <div class="empty"><x-shop.icon name="box" /><p class="mt-2.5 mb-0">{{ __('shop.home.empty') }}</p></div>
            @else
                <div class="cat-tiles" data-shop-category-tiles>
                    @foreach ($categories as $category)
                        <a class="cat-tile" href="{{ route('shop.category', $category) }}" wire:key="tile-{{ $category->id }}">
                            <span class="ic-wrap"><x-shop.icon :name="$category->icon ?? 'box'" /></span>
                            <strong>{{ $category->displayName() }}</strong>
                            <span>{{ trans_choice('shop.products_count', $productCounts[$category->id] ?? 0) }}</span>
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    @if ($badgeTabs !== [])
        @include('livewire.shop.partials.badge-tabs')
    @endif

    @if ($saasBanner)
        {{-- SaaS banner with a compact calculator (S3): presets + period for the featured product. --}}
        <x-shop.saas-banner :product="$saasBanner['product']" :payload="$saasBanner['payload']" />
    @endif

    @include('livewire.shop.partials.home-posts')

    {{-- Dealer band (S5; mockup "Dealer band"): "Become a dealer" opens the Mini App registration with the dealer mark;
         without a configured bot it opens the call-back form, so the texts don't mention Telegram then. --}}
    <section class="dealer-band" aria-labelledby="shop-home-dealer" data-shop-dealer-band>
        <div class="wrap">
            <div>
                <p class="promo-tag mb-2">{{ __('forms.dealer.tag') }}</p>
                <h2 id="shop-home-dealer">{{ __('forms.dealer.title') }}</h2>
                <ul>
                    @foreach (__($dealerViaTelegram ? 'forms.dealer.points' : 'forms.dealer.points_callback') as $point)
                        <li>{{ $point }}</li>
                    @endforeach
                </ul>
            </div>
            <div class="btns">
                <x-shop.dealer-link class="btn btn-charcoal btn-lg btn-wrap" :label="__($dealerViaTelegram ? 'forms.dealer.button' : 'forms.dealer.button_callback')" />
            </div>
        </div>
    </section>

    {{-- "Subscribe on Telegram" (S5): only the channel link (config shop.telegram_channel_url); hidden when empty. --}}
    @if ($telegramChannel)
        <section class="section" aria-labelledby="shop-home-news" data-shop-newsletter>
            <div class="wrap">
                <div class="newsletter">
                    <div>
                        <h2 id="shop-home-news">{{ __('forms.newsletter.title') }}</h2>
                        <p class="muted m-0">{{ __('forms.newsletter.text') }}</p>
                    </div>
                    <a class="btn btn-primary btn-lg btn-wrap" href="{{ $telegramChannel }}" target="_blank" rel="noopener" data-shop-telegram-channel>
                        <x-shop.icon name="tg" />{{ __('forms.newsletter.button') }}<span class="sr-only"> {{ __('forms.dealer.opens_telegram') }}</span>
                    </a>
                </div>
            </div>
        </section>
    @endif
</div>
