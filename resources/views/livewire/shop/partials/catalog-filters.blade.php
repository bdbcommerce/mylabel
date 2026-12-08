{{-- The shop list's filter panel (category page, brand page S11c): stock, brand (when $brands has 2+ options or one is
     selected), price range and the spec filters in $specFilters. A sticky side panel from 1000px, a full-screen dialog
     below it (Alpine shopCatalog). The component provides toggle(), clearFilters() and the stock/price properties. --}}
<aside id="shop-filters" class="filters-panel" :class="filtersOpen && 'is-open'" x-ref="filters"
       :role="filtersOpen ? 'dialog' : null" :aria-modal="filtersOpen ? 'true' : null" aria-labelledby="shop-filters-title"
       @keydown.tab="trapFocus($event)">
    <div class="drawer-head filters-head">
        <h2 id="shop-filters-title">{{ __('shop.filters.title') }}</h2>
        <button type="button" class="icon-btn filters-close" aria-label="{{ __('shop.filters.close') }}" @click="closeFilters()"><x-shop.icon name="close" /></button>
    </div>

    <div class="filters-scroll">
        <fieldset class="fgroup">
            <legend>{{ __('shop.filters.stock') }}</legend>
            @foreach (['' => null, 'in' => $stockCounts['in'], 'order' => $stockCounts['order']] as $value => $count)
                <label class="check" wire:key="stock-{{ $value ?: 'all' }}">
                    <input type="radio" name="stock" value="{{ $value }}" wire:model.live="stock">
                    <span>{{ $value === '' ? __('shop.filters.stock_all') : __("shop.filters.stock_{$value}") }}</span>
                    @if ($count !== null)<span class="n">{{ $count }}</span>@endif
                </label>
            @endforeach
        </fieldset>

        @if (count($brands) > 1 || $filters->brands !== [])
            <fieldset class="fgroup" data-filter-group="brand">
                <legend>{{ __('shop.filters.brand') }}</legend>
                @foreach ($brands as $option)
                    <label class="check" wire:key="brand-{{ $option['value'] }}">
                        <input type="checkbox" value="{{ $option['value'] }}" @checked(in_array($option['value'], $filters->brands, true))
                               wire:click="toggle('brand', @js($option['value']))">
                        <span>{{ $option['label'] }}</span><span class="n">{{ $option['count'] }}</span>
                    </label>
                @endforeach
            </fieldset>
        @endif

        <fieldset class="fgroup">
            <legend>{{ __('shop.filters.price') }}</legend>
            <form class="price-range" wire:submit="$refresh">
                <label>
                    <span class="caption">{{ __('shop.filters.price_from') }}</span>
                    <input class="input" type="text" inputmode="numeric" autocomplete="off" wire:model="priceFrom" data-filter-price="from">
                </label>
                <label>
                    <span class="caption">{{ __('shop.filters.price_to') }}</span>
                    <input class="input" type="text" inputmode="numeric" autocomplete="off" wire:model="priceTo" data-filter-price="to">
                </label>
                <button type="submit" class="btn btn-ghost btn-sm">{{ __('shop.filters.apply') }}</button>
            </form>
        </fieldset>

        @foreach ($specFilters as $attribute)
            @php($selected = $filters->specs[$attribute->key] ?? [])
            <fieldset class="fgroup" data-filter-group="{{ $attribute->key }}" wire:key="attr-{{ $attribute->key }}">
                <legend>{{ $attribute->label() }}</legend>
                @foreach ($facets[$attribute->key] as $option)
                    <label class="check" wire:key="opt-{{ $attribute->key }}-{{ $option['value'] }}">
                        <input type="checkbox" value="{{ $option['value'] }}" @checked(in_array($option['value'], $selected, true))
                               wire:click="toggle(@js('f.'.$attribute->key), @js($option['value']))">
                        <span>{{ $option['label'] }}</span><span class="n">{{ $option['count'] }}</span>
                    </label>
                @endforeach
            </fieldset>
        @endforeach
    </div>

    <div class="filters-foot">
        <button type="button" class="btn btn-ghost" wire:click="clearFilters">{{ __('shop.filters.clear') }}</button>
        <button type="button" class="btn btn-primary" @click="closeFilters()">{{ trans_choice('shop.filters.show', $total) }}</button>
    </div>
</aside>
