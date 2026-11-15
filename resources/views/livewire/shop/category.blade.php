{{-- Catalog category page (mockup screens 2a–2c, 12a–12e, 13a). Filters sit in a sticky side panel from 1000px and in a
     full-screen dialog below it (Alpine shopCatalog in resources/js/shop.js). Every filter change is a Livewire round
     trip and lands in the URL (App\Livewire\Shop\Category). --}}
@inject('storefront', 'App\Services\Shop\Storefront')
<div class="wrap pb-12" x-data="shopCatalog" @keydown.escape.window="closeFilters()">
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        @if ($parent)
            <span aria-hidden="true">/</span><a href="{{ route('shop.category', $parent) }}">{{ $parent->displayName() }}</a>
        @endif
        <span aria-hidden="true">/</span><span aria-current="page">{{ $name }}</span>
    </nav>

    <div class="page-head">
        <h1 id="shop-category-title">{{ $name }}</h1>
        <p class="caption">{{ trans_choice('shop.products_count', $baseTotal) }}</p>
        @if ($category->description)
            <p class="muted max-w-3xl">{{ $category->description }}</p>
        @endif

        @if ($navCategories->isNotEmpty())
            <nav class="chips chips-scroll mt-2" aria-label="{{ __('shop.category.sections') }}" data-shop-subcategories>
                @if ($parent)
                    <a class="chip" href="{{ route('shop.category', $parent) }}">{{ __('shop.catalog_all') }}</a>
                @else
                    <a class="chip is-on" href="{{ route('shop.category', $category) }}" aria-current="page">{{ __('shop.catalog_all') }} <span class="chip-n">{{ $baseTotal }}</span></a>
                @endif
                @foreach ($navCategories as $section)
                    @php($isCurrent = $section->is($category))
                    <a @class(['chip', 'is-on' => $isCurrent]) href="{{ route('shop.category', $section) }}" @if ($isCurrent) aria-current="page" @endif wire:key="sec-{{ $section->id }}">
                        {{ $section->displayName() }} <span class="chip-n">{{ $productCounts[$section->id] ?? 0 }}</span>
                    </a>
                @endforeach
            </nav>
        @endif
    </div>

    @if ($hasLabelWidget)
        {{-- Custom-label strip (label and ribbon pages, S2). wire:ignore: filter round trips keep what was typed. --}}
        <div wire:ignore>
            <x-shop.label-widget variant="compact" id="lw-cat" :cores="$labelCores" />
        </div>
    @endif

    @if ($saasTarget)
        <x-shop.saas-strip :product="$saasTarget" :price="$saasTargetPrice" />
    @endif

    @if ($baseTotal === 0)
        <div class="empty" data-shop-category-empty>
            <x-shop.icon name="box" />
            <h2 class="mt-2.5 text-xl">{{ __('shop.category.empty_title') }}</h2>
            <p class="muted">{{ __('shop.category.empty_text') }}</p>
            <a class="menu-tel" href="tel:+{{ $storefront->phoneDigits() }}">{{ $storefront->phoneDisplay() }}</a>
        </div>
    @else
        <div class="cat-layout">
            @include('livewire.shop.partials.catalog-filters')

            <div class="min-w-0">
                @include('livewire.shop.partials.catalog-results', ['nextPageUrl' => $this->pageUrl($page + 1)])
            </div>
        </div>
    @endif
</div>
