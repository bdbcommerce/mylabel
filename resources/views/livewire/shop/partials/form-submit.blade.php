{{-- Submit button with a "Sending…" state. $label; optional $class. --}}
<button type="submit" class="btn btn-primary btn-lg {{ $class ?? '' }}" wire:loading.attr="disabled" wire:target="submit" data-shop-form-submit>
    <span wire:loading.remove wire:target="submit">{{ $label }}</span>
    <span wire:loading wire:target="submit">{{ __('shop.request_page.sending') }}</span>
</button>
