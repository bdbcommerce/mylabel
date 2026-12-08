@props(['product', 'card', 'index' => null, 'note' => null])
{{-- Catalog product card (redesign 2026-12, .claude/web/storefront-redesign.md §4.7): photo (or the category icon)
     with the optional badge in its corner, brand, name (two lines at most; the image and the name link to the product),
     key specs, SKU, then the estimate price with the stock flag. One actions row: "Add to quote" (outline — orange is
     kept for each page's main action) or, for a calculable SaaS product, "Calculate price" (its configuration is
     chosen on the product page), plus the "Compare" tick. No separate "Details" button (user, 2026-12-07).
     $card comes from App\Services\Shop\ProductCards::present(); $note is an extra line (e.g. the finder's roll layout). --}}
@php($url = route('shop.product', $product))
<article {{ $attributes->class('card') }} data-product-card="{{ $product->id }}" @if ($index !== null) data-card-index="{{ $index }}" @endif>
    <div class="card-media">
        <a class="card-img" href="{{ $url }}" tabindex="-1" aria-hidden="true">
            @if ($card['image'])
                <img class="card-photo" src="{{ $card['image'] }}" alt="" loading="lazy" decoding="async">
            @else
                <span class="ph"><x-shop.icon :name="$card['icon']" /></span>
            @endif
        </a>
        <x-shop.badge :badge="$product->badge" />
    </div>
    <div class="card-body">
        @if ($product->brand)
            <div class="card-brand"><a href="{{ route('shop.brand', $product->brand) }}" data-card-brand>{{ $product->brand->name }}<span class="sr-only">: {{ __('shop.brand.all_products') }}</span></a></div>
        @endif
        <h3 class="card-title"><a href="{{ $url }}" data-card-link>{{ $product->name }}</a></h3>
        @if ($note)
            <div class="card-note" data-card-note>{{ $note }}</div>
        @endif
        @if ($card['summary'] !== '')
            <div class="card-sku card-spec">{{ $card['summary'] }}</div>
        @endif
        <div class="card-sku card-code">{{ __('shop.sku', ['sku' => $product->sku]) }}</div>
        <div class="card-buy">
            <x-shop.stock-pill :state="$card['stock']" />
            <x-shop.price :price="$card['price']" :unit="$product->unit" :from="$card['saas'] ?? false" />
        </div>
    </div>
    <div class="card-actions">
        @if ($card['saas'] ?? false)
            <a class="btn btn-secondary btn-sm" href="{{ $url }}#shop-sec-calc" data-card-calc><x-shop.icon name="calc" />{{ __('shop.saas.jump') }}<span class="sr-only">: {{ $product->name }}</span></a>
        @else
            <x-shop.quote-button :product="$product" :label="__('shop.quote_add.card_label')" variant="secondary" class="btn-sm" />
        @endif
        <x-shop.compare-tick :product="$product" />
    </div>
</article>
