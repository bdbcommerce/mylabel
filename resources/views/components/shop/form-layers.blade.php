{{-- The shop's form modals (S5): "Get a commercial offer" and "Request a call". Modal layers of Alpine shopShell
     (resources/js/shop.js): opened by any [data-shop-open="offer|callback"] (optional data-shop-prefill text), page
     scroll locked, focus moved in and kept inside, Esc / backdrop / close button close them and focus returns to the
     opener. Centered box from 601px, a bottom sheet below. --}}
@foreach (['offer' => ['title' => __('forms.offer.title'), 'component' => 'shop.offer-modal'], 'callback' => ['title' => __('forms.callback.title'), 'component' => 'shop.callback-modal']] as $name => $modal)
    <div class="layer form-layer" id="shop-{{ $name }}-modal" data-shop-layer="{{ $name }}" x-show="isOpen('{{ $name }}')" x-cloak
         role="dialog" aria-modal="true" aria-labelledby="shop-{{ $name }}-title">
        <button type="button" class="layer-backdrop" tabindex="-1" aria-label="{{ __('shop.close') }}" @click="close()"></button>
        <div class="modal-box">
            <div class="drawer-head">
                <h2 id="shop-{{ $name }}-title">{{ $modal['title'] }}</h2>
                <button type="button" class="icon-btn" aria-label="{{ __('forms.close_dialog') }}" @click="close()"><x-shop.icon name="close" /></button>
            </div>
            <div class="modal-body">
                @livewire($modal['component'], key('shop-'.$name.'-modal'))
            </div>
        </div>
    </div>
@endforeach
