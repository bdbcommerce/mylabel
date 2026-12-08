{{-- Search results (mockup "#/search"; App\Livewire\Shop\Search). Models → the consumables finder, categories, then
     product cards with "Show more". --}}
@inject('storefront', 'App\Services\Shop\Storefront')
<div class="wrap pb-12" x-data="shopCatalog">
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        <span aria-hidden="true">/</span><span aria-current="page">{{ __('shop.search_page.title') }}</span>
    </nav>

    <div class="page-head">
        <h1 id="shop-search-title">{{ $term === '' ? __('shop.search_page.title') : __('shop.search_page.results_for', ['term' => $term]) }}</h1>
        <x-shop.search-box id="shop-search-again" class="search-box-page" :value="$term" :label="__('shop.search_page.label')" :button="__('shop.search_page.submit')" />
    </div>

    @if (! $searchable)
        <p class="muted" data-shop-search-short>{{ __('shop.search_page.min_length') }}</p>
    @else
        @if ($models !== [])
            <section class="search-sec" aria-labelledby="shop-search-models" data-shop-search-models>
                <div class="group-h"><h2 id="shop-search-models">{{ __('shop.search_page.models') }}</h2><span class="pill pill-muted">{{ count($models) }}</span></div>
                <p class="caption">{{ __('shop.search_page.models_hint') }}</p>
                <ul class="fits">
                    @foreach ($models as $model)
                        <li wire:key="model-{{ $model['key'] }}">
                            <span class="model"><x-shop.icon name="lprinter" />{{ $model['name'] }}</span>
                            <span class="acts">
                                {{-- Short visible labels (redesign 2026-12); the full "Consumables for <model>" stays for screen readers. --}}
                                <a class="btn btn-secondary btn-sm" href="{{ route('shop.find', ['model' => $model['name']]) }}" aria-label="{{ __('shop.search_page.consumables_for', ['model' => $model['name']]) }}">{{ __('shop.search_page.consumables') }}</a>
                                @if ($model['product'])
                                    <a class="btn-link" href="{{ route('shop.product', $model['product']) }}">{{ __('shop.finder.device_page') }}<span class="sr-only">: {{ $model['name'] }}</span></a>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($categories->isNotEmpty())
            <section class="search-sec" aria-labelledby="shop-search-categories" data-shop-search-categories>
                <div class="group-h"><h2 id="shop-search-categories">{{ __('shop.search_page.categories') }}</h2></div>
                <div class="chips">
                    @foreach ($categories as $category)
                        <a class="chip" href="{{ route('shop.category', $category) }}" wire:key="cat-{{ $category->id }}">{{ $category->displayName() }}</a>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($products->isNotEmpty())
            <section class="search-sec" aria-labelledby="shop-search-products">
                <div class="group-h"><h2 id="shop-search-products">{{ __('shop.search_page.products') }}</h2><span class="pill pill-muted" data-shop-result-count>{{ trans_choice('shop.products_count', $total) }}</span></div>
                <div class="pgrid cols-4" wire:loading.class="is-loading" data-shop-results>
                    @foreach ($products as $product)
                        <x-shop.product-card :product="$product" :card="$cards[$product->id]" :index="$loop->index" wire:key="p-{{ $product->id }}" />
                    @endforeach
                </div>

                @if ($remaining > 0)
                    <div class="show-more">
                        <a class="btn btn-secondary btn-sm" href="{{ $this->pageUrl($page + 1) }}" rel="next" data-shop-show-more
                           @click.prevent="showMore({{ $products->count() }})" wire:loading.attr="aria-disabled">
                            {{ __('shop.search_page.show_more', ['count' => min($remaining, \App\Services\Shop\Catalog::PER_PAGE)]) }}
                        </a>
                        <p class="caption">{{ __('shop.search_page.shown', ['shown' => $products->count(), 'total' => $total]) }}</p>
                    </div>
                @endif
                <p class="caption mt-6">{{ __('shop.footer.prices_note') }}</p>
            </section>
        @endif

        @if ($models === [] && $categories->isEmpty() && $products->isEmpty())
            <div class="empty" data-shop-no-results>
                <x-shop.icon name="search" />
                <h2 class="mt-2.5 text-xl">{{ __('shop.search_page.no_results_title', ['term' => $term]) }}</h2>
                <p class="muted">{{ __('shop.search_page.no_results_text') }}</p>
                <div class="flex flex-wrap justify-center gap-2.5">
                    <a class="btn btn-secondary" href="{{ route('shop.find.labels') }}">{{ __('shop.search_page.by_size') }}</a>
                    <a class="btn btn-dark" href="tel:+{{ $storefront->phoneDigits() }}">{{ __('shop.product.call', ['phone' => $storefront->phoneDisplay()]) }}</a>
                </div>
            </div>
        @endif
    @endif
</div>
