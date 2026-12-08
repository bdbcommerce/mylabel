{{-- Compare list UI shared by every shop page (Alpine store "compare", resources/js/shop.js): the floating bar (count,
     "Compare", "Clear"; hidden on the compare page itself), the "start a new list?" dialog when a product of another
     category is ticked, and a polite live region announcing additions, removals and the 4-product limit. --}}
<div x-data="shopCompareLayer" data-compare-strings="{{ json_encode([
        'count' => __('shop.compare_list.count'),
        'full' => __('shop.compare_list.full', ['max' => \App\Livewire\Shop\Compare::MAX]),
        'added' => __('shop.compare_list.added', ['name' => ':name']),
        'removed' => __('shop.compare_list.removed', ['name' => ':name']),
        'replaceText' => __('shop.compare_list.replace_text', ['current' => ':current', 'name' => ':name']),
    ], JSON_UNESCAPED_UNICODE) }}">
    <div class="cmp-bar" x-show="barVisible()" x-cloak role="region" aria-label="{{ __('shop.compare_list.bar') }}" data-shop-compare-bar>
        <div class="wrap">
            <span class="cmp-bar-count"><x-shop.icon name="compare" /><span x-text="$store.compare.countLabel()"></span></span>
            <p class="cmp-bar-msg" x-show="$store.compare.message" x-text="$store.compare.message"></p>
            {{-- One row (redesign 2026-12): "Compare" as the strong neutral button, Clear as a named icon button. --}}
            <div class="cmp-bar-acts">
                <a class="btn btn-dark btn-sm" :href="$store.compare.url()" href="{{ route('shop.compare') }}">{{ __('shop.compare_list.open') }}</a>
                <button type="button" class="icon-btn cmp-bar-clear" @click="$store.compare.clear()" aria-label="{{ __('shop.compare_list.clear') }}" title="{{ __('shop.compare_list.clear') }}"><x-shop.icon name="close" /></button>
            </div>
        </div>
    </div>

    <div class="layer cmp-dialog" x-show="$store.compare.pending" x-cloak role="dialog" aria-modal="true" aria-labelledby="shop-cmp-dialog-title"
         aria-describedby="shop-cmp-dialog-text" @keydown.escape.stop="keep()" @keydown.tab="trap($event)" x-ref="dialog">
        <button type="button" class="layer-backdrop" tabindex="-1" aria-label="{{ __('shop.close') }}" @click="keep()"></button>
        <div class="cmp-dialog-box">
            <h2 id="shop-cmp-dialog-title">{{ __('shop.compare_list.replace_title') }}</h2>
            <p id="shop-cmp-dialog-text" x-text="replaceText()"></p>
            <div class="cmp-dialog-acts">
                <button type="button" class="btn btn-primary" x-ref="replaceButton" @click="replace()">{{ __('shop.compare_list.replace') }}</button>
                <button type="button" class="btn btn-secondary" @click="keep()">{{ __('shop.compare_list.keep') }}</button>
            </div>
        </div>
    </div>

    <p class="sr-only" aria-live="polite" x-text="$store.compare.announcement"></p>
</div>
