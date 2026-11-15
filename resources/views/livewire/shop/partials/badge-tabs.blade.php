{{-- Home product tabs "Xit savdo / Yangi / Tavsiya etamiz" (S6 pass 2; HomeBadgeTabs): visible products with that
     badge, popular first, up to 12, in a horizontal scroller. Empty tabs are left out; the block is hidden with none.
     ARIA tabs: ←/→ move between tabs. --}}
@php($first = array_key_first($badgeTabs))
<section class="section on-bg" aria-labelledby="shop-home-picks" data-shop-badge-tabs
         x-data="{ tab: @js($first), keys: @js(array_keys($badgeTabs)),
                   move(step) { const i = (this.keys.indexOf(this.tab) + step + this.keys.length) % this.keys.length; this.tab = this.keys[i]; this.$nextTick(() => document.getElementById('pick-tab-' + this.tab)?.focus()); } }">
    <div class="wrap">
        <div class="sec-head"><h2 id="shop-home-picks">{{ __('site.picks.title') }}</h2></div>
        <div class="tabs" role="tablist" aria-labelledby="shop-home-picks">
            @foreach ($badgeTabs as $badge => $products)
                <button type="button" class="tab" role="tab" id="pick-tab-{{ $badge }}" aria-controls="pick-panel-{{ $badge }}"
                        x-bind:aria-selected="(tab === '{{ $badge }}').toString()" aria-selected="{{ $badge === $first ? 'true' : 'false' }}"
                        x-bind:tabindex="tab === '{{ $badge }}' ? 0 : -1" tabindex="{{ $badge === $first ? 0 : -1 }}"
                        x-on:click="tab = '{{ $badge }}'" x-on:keydown.right.prevent="move(1)" x-on:keydown.left.prevent="move(-1)"
                        wire:key="pick-tab-{{ $badge }}" data-shop-pick-tab="{{ $badge }}">{{ \App\Enums\ProductBadge::from($badge)->label() }}</button>
            @endforeach
        </div>
        @foreach ($badgeTabs as $badge => $products)
            <div id="pick-panel-{{ $badge }}" role="tabpanel" aria-labelledby="pick-tab-{{ $badge }}" class="mt-3.5" tabindex="0"
                 x-show="tab === '{{ $badge }}'" @unless ($badge === $first) x-cloak @endunless wire:key="pick-panel-{{ $badge }}">
                <div class="scroller">
                    @foreach ($products as $product)
                        <x-shop.product-card :product="$product" :card="$tabCards[$product->id]" wire:key="pick-{{ $badge }}-{{ $product->id }}" />
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>
</section>
