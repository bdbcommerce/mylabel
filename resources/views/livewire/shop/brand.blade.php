{{-- Brand page (/brand/{slug}, S11c): every listed product of one brand. The chip row picks one category (a real link,
     so it works without JavaScript; Livewire swaps the list in place); the filter panel, toolbar, cards and "Show more"
     are the category page's (partials catalog-filters / catalog-results, Alpine shopCatalog). The brand has no logo
     or text in the CRM yet, so the header is its name and product count (App\Livewire\Shop\Brand). --}}
@inject('storefront', 'App\Services\Shop\Storefront')
<div class="wrap pb-12" x-data="shopCatalog" @keydown.escape.window="closeFilters()" data-shop-brand="{{ $brand->slug }}">
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        <span aria-hidden="true">/</span><span aria-current="page">{{ $name }}</span>
    </nav>

    <div class="page-head">
        <p class="caption">{{ __('shop.brand.eyebrow') }}</p>
        <h1 id="shop-brand-title">{{ $name }}</h1>
        <p class="caption">{{ trans_choice('shop.products_count', $baseTotal) }}</p>

        @if (count($categoryChips) > 1)
            <nav class="chips chips-scroll mt-2" aria-label="{{ __('shop.brand.categories') }}" data-shop-brand-categories>
                <a @class(['chip', 'is-on' => $selectedCategory === null]) href="{{ route('shop.brand', $brand) }}"
                   wire:click.prevent="$set('category', '')" @if ($selectedCategory === null) aria-current="page" @endif>
                    {{ __('shop.catalog_all') }} <span class="chip-n">{{ $baseTotal }}</span>
                </a>
                @foreach ($categoryChips as $chip)
                    @php($isCurrent = $selectedCategory?->is($chip['category']) ?? false)
                    <a @class(['chip', 'is-on' => $isCurrent]) href="{{ route('shop.brand', ['brand' => $brand, 'category' => $chip['category']->slug]) }}"
                       wire:click.prevent="$set('category', @js($chip['category']->slug))" @if ($isCurrent) aria-current="page" @endif
                       wire:key="bcat-{{ $chip['category']->id }}" data-brand-category="{{ $chip['category']->slug }}">
                        {{ $chip['category']->displayName() }} <span class="chip-n">{{ $chip['count'] }}</span>
                    </a>
                @endforeach
            </nav>
        @endif
    </div>

    <div class="cat-layout">
        @include('livewire.shop.partials.catalog-filters')

        <div class="min-w-0">
            @include('livewire.shop.partials.catalog-results', ['nextPageUrl' => $this->pageUrl($page + 1)])
        </div>
    </div>
</div>
