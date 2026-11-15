{{-- A product row's links: photos (products.manage), SaaS rates (admin, SaaS products), the shop (visible products). --}}
<div class="mt-1 flex flex-wrap items-center gap-x-1 sm:mt-0">
    @if ($canManage)
        <a href="{{ route('crm.products.images', $product) }}" class="{{ $linkClass }}" aria-label="{{ __('products.list.photos_label', ['name' => $product->name]) }}" data-photos-link="{{ $product->id }}">
            <x-crm.icon name="image" :size="14" /> {{ __('products.list.photos') }}
        </a>
    @endif
    @if ($isAdmin && in_array($product->category_id, $saasCategoryIds, true))
        <a href="{{ route('crm.products.saas-pricing', $product) }}" class="{{ $linkClass }}" aria-label="{{ __('products.list.saas_label', ['name' => $product->name]) }}" data-saas-pricing-link="{{ $product->id }}">
            <x-crm.icon name="price-types" :size="14" /> {{ __('products.list.saas') }}
        </a>
    @endif
    @if (\App\Services\Shop\Catalog::isVisible($product))
        <a href="{{ route('shop.product', $product) }}" target="_blank" rel="noopener" class="{{ $linkClass }}" aria-label="{{ __('products.list.shop_label', ['name' => $product->name]) }}" data-shop-link="{{ $product->id }}">
            <x-crm.icon name="external" :size="14" /> {{ __('products.list.shop') }}
        </a>
    @endif
</div>
