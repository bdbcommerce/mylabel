{{-- Request details, step 2 of 3 (App\Livewire\Shop\RequestDetails; mockup section 8a). Errors: a role=alert summary
     that takes focus, each item linked to its field; fields carry aria-invalid + aria-describedby. Inputs are 16px
     (no zoom on phones), targets 48px. The honeypot sits off-screen, out of the tab order and the accessibility tree. --}}
@use('App\Services\Shop\SaasShowcase')
@inject('storefront', 'App\Services\Shop\Storefront')
@php
    $fieldAnchors = [
        'company_name' => 'rq-company_name',
        'stir' => 'rq-stir',
        'name' => 'rq-name',
        'phone' => 'rq-phone',
        'contact_preference' => 'rq-contact_preference-phone',
        'delivery' => 'rq-delivery-address',
        'region' => 'rq-region',
        'address' => 'rq-address',
        'note' => 'rq-note',
        'consent' => 'rq-consent',
    ];
    $invalid = fn (string $field): bool => $errors->has($field);
    $describedBy = fn (string $field, ?string $hint = null): string => trim(($hint ?? '').' '.($errors->has($field) ? "rq-{$field}-err" : ''));
@endphp
<div class="wrap pb-12" x-data
     @shop-request-errors.window="$nextTick(() => document.getElementById('rq-errors')?.focus())" data-shop-request-page>
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        <span aria-hidden="true">/</span><a href="{{ route('shop.quote') }}">{{ __('shop.quote_page.title') }}</a>
        <span aria-hidden="true">/</span><span aria-current="page">{{ __('shop.request_page.title') }}</span>
    </nav>

    <div class="page-head">
        <h1 id="shop-request-title" tabindex="-1">{{ __('shop.request_page.title') }}</h1>
        @include('livewire.shop.partials.quote-stepper', ['step' => 2])
    </div>

    <div class="q-layout q-layout-form">
        <form wire:submit="submit" novalidate data-shop-request-form>
            @if ($errors->any())
                <div class="err-summary" id="rq-errors" role="alert" tabindex="-1" aria-labelledby="rq-errors-title" data-shop-request-errors>
                    <h2 id="rq-errors-title">{{ __('shop.request_page.errors_title') }}</h2>
                    <ul>
                        @foreach ($errors->getMessages() as $field => $messages)
                            @if (isset($fieldAnchors[$field]))
                                <li><a href="#{{ $fieldAnchors[$field] }}">{{ $messages[0] }}</a></li>
                            @elseif ($field === 'quote_list')
                                <li><a href="{{ route('shop.quote') }}">{{ $messages[0] }}</a></li>
                            @elseif ($field === 'throttle')
                                <li><span>{{ $messages[0] }}</span> <a href="tel:+{{ $storefront->phoneDigits() }}">{{ $storefront->phoneDisplay() }}</a></li>
                            @else
                                <li>{{ $messages[0] }}</li>
                            @endif
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($dropped !== [])
                <div class="notice notice-warn" data-shop-request-dropped>
                    <x-shop.icon name="info" />
                    <p>{{ __('shop.quote_page.dropped', ['names' => implode(', ', $dropped)]) }}</p>
                </div>
            @endif

            <div class="notice">
                <x-shop.icon name="info" />
                <p><strong>{{ __('shop.request_page.no_payment') }}</strong> {{ __('shop.request_page.no_payment_text') }}</p>
            </div>

            <div class="form-card">
                <h2>{{ __('shop.request_page.company') }}</h2>
                <div class="grid-2">
                    <div class="field">
                        <label for="rq-company_name">{{ __('shop.request_page.company_name') }} <span class="opt">— {{ __('shop.request_page.optional') }}</span></label>
                        <input class="input" id="rq-company_name" wire:model="company_name" autocomplete="organization" maxlength="255"
                               @if ($invalid('company_name')) aria-invalid="true" @endif aria-describedby="{{ $describedBy('company_name') }}">
                        @error('company_name')<p class="field-error" id="rq-company_name-err">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="rq-stir">{{ __('shop.request_page.stir') }} <span class="opt">— {{ __('shop.request_page.optional') }}</span></label>
                        <input class="input" id="rq-stir" wire:model="stir" inputmode="numeric" autocomplete="off" maxlength="17"
                               @if ($invalid('stir')) aria-invalid="true" @endif aria-describedby="{{ $describedBy('stir', 'rq-stir-hint') }}">
                        <p class="hint" id="rq-stir-hint">{{ __('shop.request_page.stir_hint') }}</p>
                        @error('stir')<p class="field-error" id="rq-stir-err">{{ $message }}</p>@enderror
                    </div>
                </div>
            </div>

            <div class="form-card">
                <h2>{{ __('shop.request_page.contact') }}</h2>
                <div class="grid-2">
                    <div class="field">
                        <label for="rq-name">{{ __('shop.request_page.name') }}</label>
                        <input class="input" id="rq-name" wire:model="name" autocomplete="name" maxlength="120" required aria-required="true"
                               @if ($invalid('name')) aria-invalid="true" @endif aria-describedby="{{ $describedBy('name') }}">
                        @error('name')<p class="field-error" id="rq-name-err">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="rq-phone">{{ __('shop.request_page.phone') }}</label>
                        <input class="input" id="rq-phone" type="tel" wire:model="phone" autocomplete="tel" inputmode="tel" maxlength="20" placeholder="+998 90 123 45 67"
                               required aria-required="true" @if ($invalid('phone')) aria-invalid="true" @endif aria-describedby="{{ $describedBy('phone', 'rq-phone-hint') }}">
                        <p class="hint" id="rq-phone-hint">{{ __('shop.request_page.phone_hint') }}</p>
                        @error('phone')<p class="field-error" id="rq-phone-err">{{ $message }}</p>@enderror
                    </div>
                </div>
                <fieldset class="q-fieldset" @if ($invalid('contact_preference')) aria-describedby="rq-contact_preference-err" @endif>
                    <legend class="legend">{{ __('shop.request_page.contact_how') }}</legend>
                    <div class="choice-grid cols-2">
                        @foreach ($contactPreferences as $preference)
                            <label class="choice">
                                <input type="radio" id="rq-contact_preference-{{ $preference->value }}" name="contact_preference" value="{{ $preference->value }}" wire:model="contact_preference">
                                <div><strong>{{ $preference->label() }}</strong><span>{{ __("shop.request_page.contact_hint.{$preference->value}") }}</span></div>
                            </label>
                        @endforeach
                    </div>
                    @error('contact_preference')<p class="field-error mt-2" id="rq-contact_preference-err">{{ $message }}</p>@enderror
                </fieldset>
            </div>

            <div class="form-card">
                <h2>{{ __('shop.request_page.delivery') }}</h2>
                <fieldset class="q-fieldset" @if ($invalid('delivery')) aria-describedby="rq-delivery-err" @endif>
                    <legend class="legend">{{ __('shop.request_page.delivery_how') }}</legend>
                    <div class="choice-grid cols-3">
                        @foreach ($deliveries as $choice)
                            <label class="choice">
                                <input type="radio" id="rq-delivery-{{ $choice->value }}" name="delivery" value="{{ $choice->value }}" wire:model.live="delivery"
                                       @if ($invalid('delivery')) aria-invalid="true" @endif>
                                <div>
                                    <strong>{{ $choice->label() }}</strong>
                                    @if ($choice === \App\Enums\OfferDeliveryChoice::Pickup)
                                        <span data-shop-pickup-address>{{ filled($pickupAddress) ? $pickupAddress : __('shop.request_page.delivery_hint.pickup_unknown') }}</span>
                                    @else
                                        <span>{{ __("shop.request_page.delivery_hint.{$choice->value}") }}</span>
                                    @endif
                                </div>
                            </label>
                        @endforeach
                    </div>
                    @error('delivery')<p class="field-error mt-2" id="rq-delivery-err">{{ $message }}</p>@enderror
                </fieldset>

                @if ($delivery === \App\Enums\OfferDeliveryChoice::Address->value)
                    <div class="grid-2" data-shop-address-fields>
                        <div class="field">
                            <label for="rq-region">{{ __('shop.request_page.region') }}</label>
                            <select class="input" id="rq-region" wire:model="region" required aria-required="true"
                                    @if ($invalid('region')) aria-invalid="true" @endif aria-describedby="{{ $describedBy('region') }}">
                                <option value="">{{ __('shop.request_page.region_pick') }}</option>
                                @foreach ($regions as $regionCase)
                                    <option value="{{ $regionCase->value }}">{{ $regionCase->label() }}</option>
                                @endforeach
                            </select>
                            @error('region')<p class="field-error" id="rq-region-err">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="rq-address">{{ __('shop.request_page.address') }}</label>
                            <input class="input" id="rq-address" wire:model="address" autocomplete="street-address" maxlength="500" required aria-required="true"
                                   placeholder="{{ __('shop.request_page.address_placeholder') }}"
                                   @if ($invalid('address')) aria-invalid="true" @endif aria-describedby="{{ $describedBy('address') }}">
                            @error('address')<p class="field-error" id="rq-address-err">{{ $message }}</p>@enderror
                        </div>
                    </div>
                @endif
                @if ($delivery === \App\Enums\OfferDeliveryChoice::Pickup->value && filled($pickupAddress))
                    <p class="caption m-0" data-shop-pickup-note><x-shop.icon name="pin" class="ic ic-sm" /> {{ __('shop.request_page.pickup_note', ['address' => $pickupAddress]) }}</p>
                @endif
            </div>

            <div class="form-card">
                <h2>{{ __('shop.request_page.comment') }}</h2>
                <div class="field">
                    <label for="rq-note">{{ __('shop.request_page.note') }} <span class="opt">— {{ __('shop.request_page.optional') }}</span></label>
                    <textarea class="input" id="rq-note" wire:model="note" rows="4" maxlength="2000"
                              @if ($invalid('note')) aria-invalid="true" @endif aria-describedby="{{ $describedBy('note', 'rq-note-hint') }}"></textarea>
                    <p class="hint" id="rq-note-hint">{{ __('shop.request_page.note_hint') }}</p>
                    @error('note')<p class="field-error" id="rq-note-err">{{ $message }}</p>@enderror
                </div>

                {{-- Honeypot: off-screen, not focusable, hidden from screen readers; bots that fill it get a fake success. --}}
                <div class="hp-field" aria-hidden="true">
                    <label for="rq-website">{{ __('shop.request_page.honeypot') }}</label>
                    <input type="text" id="rq-website" name="{{ \App\Services\Shop\QuoteRequest::HONEYPOT }}" wire:model="website" tabindex="-1" autocomplete="off">
                </div>

                <label class="check">
                    <input type="checkbox" id="rq-consent" wire:model="consent" required aria-required="true"
                           @if ($invalid('consent')) aria-invalid="true" @endif aria-describedby="{{ $describedBy('consent') }}">
                    <span>{{ __('shop.request_page.consent') }} <x-shop.privacy-link /></span>
                </label>
                @error('consent')<p class="field-error" id="rq-consent-err">{{ $message }}</p>@enderror

                <div class="mt-4 flex flex-wrap gap-2.5">
                    <button type="submit" class="btn btn-primary btn-lg" wire:loading.attr="disabled" wire:target="submit" data-shop-request-submit>
                        <span wire:loading.remove wire:target="submit">{{ __('shop.request_page.submit') }}</span>
                        <span wire:loading wire:target="submit">{{ __('shop.request_page.sending') }}</span>
                    </button>
                    <a class="btn btn-ghost btn-lg" href="{{ route('shop.quote') }}">{{ __('shop.request_page.back') }}</a>
                </div>
            </div>
        </form>

        <aside class="summary" aria-labelledby="rq-sum-title" data-shop-request-summary>
            <h2 id="rq-sum-title">{{ __('shop.request_page.summary') }}</h2>
            <ul class="mini-lines">
                @foreach ($summary->lines as $line)
                    <li wire:key="rq-line-{{ $line->key }}">
                        <span>
                            {{ $line->product->name }} ×
                            @if ($line->isSaas())
                                {{ trans_choice('saas.period', $line->months, ['count' => $line->months]) }}
                                <span class="q-mini">{{ $line->configuration }}</span>
                            @else
                                {{ SaasShowcase::number($line->qty) }} {{ \App\Models\Product::unitLabel($line->product->unit) }}
                            @endif
                        </span>
                        <span>{{ $line->needsPrice() ? __('shop.quote_page.price_needed') : SaasShowcase::money($line->lineTotal) }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="sum-row"><span>{{ __('shop.quote_page.vat') }}</span><span>{{ SaasShowcase::money($summary->vatTotal) }}</span></div>
            <div class="sum-total">
                <span>{{ __('shop.quote_page.total') }} <span class="est-tag">{{ __('shop.quote_page.estimate_tag') }}</span></span>
                <strong>{{ SaasShowcase::money($summary->total) }}</strong>
            </div>
            <p class="caption m-0">{{ __('shop.request_page.summary_note') }}</p>
            <a class="link-ui q-edit-link" href="{{ route('shop.quote') }}">{{ __('shop.request_page.edit_list') }}</a>
        </aside>
    </div>
</div>
