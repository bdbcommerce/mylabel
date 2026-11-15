{{-- Quote List feedback on every shop page (App\Livewire\Shop\QuoteHub; Alpine store "quote" in resources/js/shop.js):
     the toast after "Add to quote" (message + "Open list"; also read out by the polite live region) and, below 901px,
     the phone Quote List bar (count + "Open list"). The bar is hidden on the Quote List / Request details / Sent pages
     and on product pages, whose own price bar has the button (mockup updateBars()). It stacks with the Compare bar
     (syncBottomBars). The component never re-renders, so Alpine owns everything inside. --}}
<div class="contents">
    <div class="q-toast" x-data x-show="$store.quote.toast" x-cloak data-shop-quote-toast
         @mouseenter="$store.quote.holdToast()" @mouseleave="$store.quote.releaseToast()" @focusin="$store.quote.holdToast()" @focusout="$store.quote.releaseToast()">
        <x-shop.icon name="check" x-show="$store.quote.ok" />
        <span x-text="$store.quote.toast"></span>
        <a class="btn" href="{{ route('shop.quote') }}" x-show="$store.quote.ok">{{ __('shop.quote_add.open') }}</a>
        <button type="button" class="icon-btn" aria-label="{{ __('shop.close') }}" @click="$store.quote.hideToast()"><x-shop.icon name="close" /></button>
    </div>
    <p class="sr-only" aria-live="polite" x-data x-text="$store.quote.announcement" data-shop-quote-live></p>

    <div class="q-bar" x-data x-show="$store.quote.barVisible()" x-cloak role="region" aria-label="{{ __('shop.quote.list') }}" data-shop-quote-bar>
        <div class="q-bar-txt">
            <strong x-text="$store.quote.countLabel()">{{ trans_choice('shop.quote_add.count_plain', $count, ['count' => $count]) }}</strong>
            <span>{{ __('shop.quote_add.bar_note') }}</span>
        </div>
        <a class="btn btn-primary" href="{{ route('shop.quote') }}">{{ __('shop.quote_add.open') }}</a>
    </div>
</div>
