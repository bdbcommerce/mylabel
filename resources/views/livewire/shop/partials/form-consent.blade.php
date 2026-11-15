{{-- Honeypot (off-screen, not focusable, hidden from screen readers; a bot that fills it gets a fake success) and the
     required consent of a shop lead form (S5). $prefix. --}}
<div class="hp-field" aria-hidden="true">
    <label for="{{ $prefix }}-website">{{ __('shop.request_page.honeypot') }}</label>
    <input type="text" id="{{ $prefix }}-website" name="{{ \App\Services\Shop\QuoteRequest::HONEYPOT }}" wire:model="website" tabindex="-1" autocomplete="off">
</div>
<label class="check">
    <input type="checkbox" id="{{ $prefix }}-consent" wire:model="consent" required aria-required="true"
           @error('consent') aria-invalid="true" aria-describedby="{{ $prefix }}-consent-err" @enderror>
    <span>{{ __('shop.request_page.consent') }} <x-shop.privacy-link /></span>
</label>
@error('consent')<p class="field-error" id="{{ $prefix }}-consent-err">{{ $message }}</p>@enderror
