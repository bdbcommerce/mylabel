@props(['product', 'label' => null, 'qty' => '1', 'inList' => null, 'showState' => true, 'saas' => false, 'variant' => 'primary'])
{{-- "Add to quote" (S4; Alpine store "quote" in resources/js/shop.js → App\Livewire\Shop\QuoteHub). Products with no
     Client price can be added too (they become "price needed" lines). The button stays where it is after adding (focus
     is never lost); adding again raises the quantity. Below it, "In your list · Open list" while the product is on the
     list (rendered by the server too, so it is right before JavaScript). $qty: an Alpine expression for the quantity
     (the product page's stepper), default 1. $showState: false where the state line has no room (phone price bar).
     $saas: a calculable SaaS product; the click asks the page's calculator (event shop-saas-add) to add its configuration.
     $variant: primary (the page's main action: product page, phone bar) or secondary (product cards — orange only for
     the main action, redesign 2026-12). --}}
@php($inList ??= app(\App\Services\Shop\QuoteList::class)->contains($product->id))
<div class="q-add" x-data="{ quoteId: {{ (int) $product->id }} }">
    <button type="button" {{ $attributes->class(['btn', $variant === 'secondary' ? 'btn-secondary' : 'btn-primary']) }} data-shop-add-to-quote="{{ $product->id }}"
            @if ($saas) @click="$dispatch('shop-saas-add')" @else @click="$store.quote.add(quoteId, {{ $qty }})" @endif :aria-disabled="$store.quote.busy ? 'true' : 'false'">
        <x-shop.icon name="list" />{{ $label ?? __('shop.product.add_to_quote') }}<span class="sr-only">: {{ $product->name }}</span>
    </button>
    @if ($showState)
        <p class="in-quote" x-show="$store.quote.has(quoteId)" @unless ($inList) style="display: none" @endunless data-shop-in-quote>
            <span class="ok"><x-shop.icon name="check" class="ic ic-sm" />{{ __('shop.quote_add.in_list') }}</span>
            <a class="link-ui" href="{{ route('shop.quote') }}">{{ __('shop.quote_add.open') }}</a>
        </p>
    @endif
</div>
