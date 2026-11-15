{{-- "Request a call" modal body (App\Livewire\Shop\CallbackModal; mockup #modal-call), inside the layer
     [data-shop-layer="callback"] (x-shop.form-layers). Same error / thank-you focus handling as the offer modal. --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@php($prefix = 'cb')
<div x-data
     x-on:shop-form-errors.window="$event.detail.form === '{{ $prefix }}' && $nextTick(() => document.getElementById('{{ $prefix }}-errors')?.focus())"
     x-on:shop-form-sent.window="$event.detail.form === '{{ $prefix }}' && $nextTick(() => document.getElementById('{{ $prefix }}-done')?.focus())"
     x-on:shop-form-opened.window="$event.detail.name === 'callback' && shopFormOpened($wire, 'comment', $event.detail.prefill)"
     data-shop-callback-form>
    @if ($sent)
        <div class="success-box" id="{{ $prefix }}-done" tabindex="-1" data-shop-form-done>
            <div class="tick"><x-shop.icon name="check" /></div>
            <h3>{{ __('forms.callback.done_title') }}</h3>
            <p>{{ __('forms.callback.done_text') }}</p>
            <button type="button" class="btn btn-secondary" @click="close()">{{ __('shop.close') }}</button>
        </div>
    @else
        <form wire:submit="submit" novalidate>
            <p class="muted">{{ __('forms.callback.intro') }}</p>
            @include('livewire.shop.partials.form-errors', ['fields' => ['name', 'phone', 'comment', 'consent']])
            @include('livewire.shop.partials.form-contact', ['autofocus' => true])
            @include('livewire.shop.partials.form-field', ['field' => 'comment', 'type' => 'textarea', 'label' => __('forms.callback.comment'), 'optional' => true, 'attrs' => 'maxlength="1000"'])
            @include('livewire.shop.partials.form-consent')
            @include('livewire.shop.partials.form-submit', ['label' => __('forms.callback.submit'), 'class' => 'btn-block'])
            <p class="hint mt-2.5 text-center">{{ __('forms.callback.hours', ['hours' => __('shop.hours')]) }}</p>
        </form>
    @endif
</div>
