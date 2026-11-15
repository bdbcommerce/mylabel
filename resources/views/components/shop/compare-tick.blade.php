@props(['product'])
{{-- "Compare" tick box for a product card or the product page (Alpine store "compare", resources/js/shop.js). The list
     lives in the browser; ticking a product of another category asks first, a fifth product is refused. --}}
<label {{ $attributes->class('check cmp-tick') }} x-data="shopCompareTick(@js(\App\Livewire\Shop\Compare::browserItem($product)))">
    <input type="checkbox" :checked="checked()" @change="toggle($event)" data-compare-id="{{ $product->id }}">
    <span>{{ __('shop.compare_list.tick') }}<span class="sr-only">: {{ $product->name }}</span></span>
</label>
