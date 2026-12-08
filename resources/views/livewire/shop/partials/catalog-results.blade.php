{{-- The shop list's results column (category page, brand page S11c): count, Filters button, sort, applied-filter chips,
     the product cards and "Show more" ($nextPageUrl = its crawlable href). --}}
<div class="toolbar">
    <span class="count" aria-live="polite" data-shop-result-count>{{ trans_choice('shop.products_count', $total) }}</span>
    <button type="button" class="btn btn-secondary btn-filters" x-ref="filtersButton" @click="openFilters()"
            aria-controls="shop-filters" :aria-expanded="filtersOpen" aria-expanded="false">
        <x-shop.icon name="filter" /><span>{{ __('shop.filters.title') }}@if ($applied !== []) ({{ count($applied) }})@endif</span>
    </button>
    <div class="sort">
        <label for="shop-sort" class="caption">{{ __('shop.sort.label') }}</label>
        <select id="shop-sort" class="input" wire:model.live="sort">
            @foreach (\App\Services\Shop\CatalogFilters::SORTS as $option)
                <option value="{{ $option }}">{{ __("shop.sort.{$option}") }}</option>
            @endforeach
        </select>
    </div>
</div>

@if ($applied !== [])
    <div class="chips applied" aria-label="{{ __('shop.filters.applied') }}" role="group" data-shop-applied>
        @foreach ($applied as $chip)
            <button type="button" class="chip chip-x" wire:key="chip-{{ $loop->index }}-{{ $chip['label'] }}"
                    @if ($chip['action'] === 'toggle') wire:click="toggle(@js($chip['group']), @js($chip['value']))"
                    @elseif ($chip['action'] === 'stock') wire:click="$set('stock', '')"
                    @else wire:click="clearPrice" @endif
                    aria-label="{{ __('shop.filters.remove', ['label' => $chip['label']]) }}">
                {{ $chip['label'] }} <x-shop.icon name="close" class="ic ic-sm" />
            </button>
        @endforeach
        <button type="button" class="chip" wire:click="clearFilters">{{ __('shop.filters.clear_all') }}</button>
    </div>
@endif

<h2 class="sr-only">{{ __('shop.category.products') }}</h2>
@if ($products->isEmpty())
    <div class="empty" data-shop-no-results>
        <x-shop.icon name="search" />
        <h3 class="mt-2.5 text-xl">{{ __('shop.category.no_results_title') }}</h3>
        <p class="muted">{{ __('shop.category.no_results_text') }}</p>
        <div class="flex flex-wrap justify-center gap-2.5">
            <button type="button" class="btn btn-secondary" wire:click="clearFilters">{{ __('shop.filters.clear') }}</button>
            <a class="btn btn-dark" href="tel:+{{ $storefront->phoneDigits() }}">{{ __('shop.product.call', ['phone' => $storefront->phoneDisplay()]) }}</a>
            <button type="button" class="btn btn-secondary" aria-haspopup="dialog" aria-controls="shop-offer-modal" data-shop-open="offer">{{ __('shop.cta.offer') }}</button>
        </div>
    </div>
@else
    <div class="pgrid" wire:loading.class="is-loading" data-shop-results>
        @foreach ($products as $product)
            <x-shop.product-card :product="$product" :card="$cards[$product->id]" :index="$loop->index" wire:key="p-{{ $product->id }}" />
        @endforeach
    </div>

    @if ($remaining > 0)
        <div class="show-more">
            <a class="btn btn-secondary btn-sm" href="{{ $nextPageUrl }}" rel="next" data-shop-show-more
               @click.prevent="showMore({{ $products->count() }})" wire:loading.attr="aria-disabled">
                {{ __('shop.category.show_more', ['count' => min($remaining, \App\Services\Shop\Catalog::PER_PAGE)]) }}
            </a>
            <p class="caption">{{ __('shop.category.shown', ['shown' => $products->count(), 'total' => $total]) }}</p>
        </div>
    @endif
@endif

<p class="caption mt-6">{{ __('shop.footer.prices_note') }}</p>
