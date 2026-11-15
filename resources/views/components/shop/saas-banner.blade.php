@props(['product', 'payload'])
{{-- Home SaaS banner (S3, user 2026-10-31; mockup "saas-banner" / #home-saas): a compact calculator for the featured
     product (config shop.saas_banner_sku, App\Services\Shop\SaasShowcase::banner()): presets and period only, with the
     live monthly price and period total (Alpine shopSaasCalc, compact). "Calculate" opens the product page starting
     from the chosen preset and period (?preset=&months=). Rendered with the server's default quote. --}}
@use('App\Services\Shop\SaasShowcase')
@php
    $calcId = 'hm';
    $quote = $payload['quote'];
    $values = $quote['values'];
    $productUrl = route('shop.product', $product);
    $config = [
        'id' => $calcId,
        'resources' => $payload['resources'],
        'periods' => $payload['periods'],
        'presets' => $payload['presets'],
        'vatRate' => $payload['vat_rate'],
        'values' => $values,
        'months' => $quote['months'],
        'locale' => app()->getLocale(),
        'readUrl' => false,
        'productUrl' => $productUrl,
        'strings' => SaasShowcase::strings(),
    ];
    $presetOn = fn (array $preset): bool => collect($preset['values'])->every(fn ($value, $key) => ($values[$key] ?? null) === $value);
    $category = $product->category?->parent ?? $product->category;
@endphp
<section class="saas-banner" aria-labelledby="saas-banner-title" data-shop-saas-banner>
    <div class="wrap">
        <div>
            <div class="eyebrow">{{ __('shop.saas.banner_eyebrow') }}</div>
            <h2 id="saas-banner-title">{{ __('shop.saas.banner_title') }}</h2>
            <ul>
                @foreach (__('shop.saas.banner_points') as $point)
                    <li>{{ $point }}</li>
                @endforeach
            </ul>
        </div>
        <div class="lbl-card sc-home" x-data="shopSaasCalc(@js($config))" wire:ignore>
            <h3>{{ $product->name }}</h3>
            <p class="caption m-0">{{ __('shop.saas.banner_text') }}</p>
            <div class="sc-presets" role="group" aria-labelledby="{{ $calcId }}-pre-h">
                <p class="sc-label" id="{{ $calcId }}-pre-h">{{ __('shop.saas.presets') }}</p>
                <div class="chips">
                    @foreach ($payload['presets'] as $preset)
                        <button type="button" class="chip sc-preset" data-saas-preset="{{ $preset['key'] }}"
                                aria-pressed="{{ $presetOn($preset) ? 'true' : 'false' }}" :aria-pressed="isPreset(@js($preset['key'])) ? 'true' : 'false'"
                                @click="applyPreset(@js($preset['key']))">{{ $preset['label'] }}</button>
                    @endforeach
                </div>
            </div>
            @include('livewire.shop.partials.saas-periods', ['calcId' => $calcId, 'periods' => $payload['periods'], 'months' => $quote['months']])
            <div class="sc-home-price">
                <span>{{ __('shop.saas.monthly') }} <strong data-saas-monthly x-text="money(quote.monthly)">{{ SaasShowcase::money($quote['monthly_price']) }}</strong></span>
                <span class="caption">
                    <span x-text="totalLabel()">{{ __('shop.saas.total', ['period' => trans_choice('saas.period', $quote['months'], ['count' => $quote['months']])]) }}</span>:
                    <span data-saas-total x-text="money(quote.total)">{{ SaasShowcase::money($quote['total']) }}</span> · {{ __('shop.product.bar_estimate') }}
                </span>
            </div>
            <p class="sc-cfgline" data-saas-config x-text="configText()">{{ $quote['configuration'] }}</p>
            <p class="sr-only" aria-live="polite" x-text="announced"></p>
            <div class="lc-actions">
                <a class="btn btn-primary" href="{{ $productUrl }}" :href="calculateUrl()" data-saas-calculate>
                    <x-shop.icon name="calc" />{{ __('shop.saas.calculate') }}<span class="sr-only">: {{ $product->name }}</span>
                </a>
                @if ($category)
                    <a class="btn btn-ghost" href="{{ route('shop.category', $category) }}">{{ __('shop.saas.all_services') }}</a>
                @endif
            </div>
        </div>
    </div>
</section>
