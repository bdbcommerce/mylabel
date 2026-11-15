{{-- "Get a commercial offer" modal body (App\Livewire\Shop\OfferModal; mockup #modal-offer). Sits inside the layer
     [data-shop-layer="offer"] (x-shop.form-layers), which handles the focus trap, Esc and the return of focus. Errors:
     the linked summary takes focus; after sending, the thank-you box takes focus. The "include the Quote List" tick
     follows the Alpine store "quote" (hidden while the list is empty). --}}
@php($prefix = 'om')
<div x-data
     x-on:shop-form-errors.window="$event.detail.form === '{{ $prefix }}' && $nextTick(() => document.getElementById('{{ $prefix }}-errors')?.focus())"
     x-on:shop-form-sent.window="$event.detail.form === '{{ $prefix }}' && $nextTick(() => document.getElementById('{{ $prefix }}-done')?.focus())"
     x-on:shop-form-opened.window="$event.detail.name === 'offer' && shopFormOpened($wire, 'need', $event.detail.prefill)"
     data-shop-offer-form>
    @if ($sent)
        <div class="success-box" id="{{ $prefix }}-done" tabindex="-1" data-shop-form-done>
            <div class="tick"><x-shop.icon name="check" /></div>
            <h3>{{ __('forms.offer.done_title') }}</h3>
            <p>{{ __('forms.offer.done_text') }}</p>
            <button type="button" class="btn btn-secondary" @click="close()">{{ __('shop.close') }}</button>
        </div>
    @else
        <form wire:submit="submit" novalidate>
            <p class="muted">{{ __('forms.offer.intro') }}</p>
            @include('livewire.shop.partials.form-errors', ['fields' => ['name', 'phone', 'company', 'stir', 'need', 'consent']])
            @include('livewire.shop.partials.form-contact', ['autofocus' => true])
            <div class="grid-2">
                @include('livewire.shop.partials.form-field', ['field' => 'company', 'label' => __('shop.request_page.company_name'), 'optional' => true, 'attrs' => 'autocomplete="organization" maxlength="255"'])
                @include('livewire.shop.partials.form-field', ['field' => 'stir', 'label' => __('shop.request_page.stir'), 'optional' => true, 'hint' => __('shop.request_page.stir_hint'), 'attrs' => 'inputmode="numeric" autocomplete="off" maxlength="17"'])
            </div>
            @include('livewire.shop.partials.form-field', ['field' => 'need', 'type' => 'textarea', 'label' => __('forms.offer.need'), 'hint' => __('forms.offer.need_hint'), 'attrs' => 'maxlength="2000"', 'optional' => false])
            <label class="check" x-show="$store.quote.count > 0" @if (app(\App\Services\Shop\QuoteList::class)->isEmpty()) style="display: none" @endif data-shop-offer-include>
                <input type="checkbox" id="{{ $prefix }}-include" wire:model="include">
                <span>{{ __('forms.offer.include') }} <span class="muted" x-text="$store.quote.itemsLabel()"></span></span>
            </label>
            @include('livewire.shop.partials.form-consent')
            @include('livewire.shop.partials.form-submit', ['label' => __('forms.offer.submit'), 'class' => 'btn-block'])
        </form>
    @endif
</div>
