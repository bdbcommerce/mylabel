@props(['product', 'card', 'index' => null, 'note' => null])
{{-- Catalog product card (mockup "card"): photo (or the category icon) with the optional badge in its corner, brand,
     name, key specs, SKU, stock flag and the estimate price. Actions (S4, mockup card()): "Add to quote" (a calculable
     SaaS product: "Calculate price", its configuration is chosen on the product page), then "Details" and the
     "Compare" tick. $card comes
     from App\Services\Shop\ProductCards::present(); $note is an extra line (e.g. the finder's roll layout). --}}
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
            <div class="card-sku">{{ $card['summary'] }}</div>
        @endif
        <div class="card-sku">{{ __('shop.sku', ['sku' => $product->sku]) }}</div>
        <div><x-shop.stock-pill :state="$card['stock']" /></div>
        <x-shop.price :price="$card['price']" :unit="$product->unit" :from="$card['saas'] ?? false" />
    </div>
    <div class="card-actions">
        @if ($card['saas'] ?? false)
            <a class="btn btn-primary btn-block" href="{{ $url }}#shop-sec-calc" data-card-calc><x-shop.icon name="calc" />{{ __('shop.saas.jump') }}<span class="sr-only">: {{ $product->name }}</span></a>
        @else
            <x-shop.quote-button :product="$product" :label="__('shop.quote_add.card_label')" class="btn-block" />
        @endif
        <div class="card-sub">
            <a class="btn btn-ghost" href="{{ $url }}">{{ __('shop.card.details') }}<span class="sr-only">: {{ $product->name }}</span></a>
            <x-shop.compare-tick :product="$product" />
        </div>
    </div>
</article>
