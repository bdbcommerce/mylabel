{{-- SaaS calculator on the product page (S3, user 2026-10-31; mockup screens 13b–13d). $saas = SaasCalculator::shopPayload().
     Range sliders with an exact number box (−/+), on/off add-ons, one-of options, presets and the period; the price
     is worked out in the browser (Alpine shopSaasCalc, resources/js/shop.js) with the server's formula, and the page
     is rendered with the server's default quote, so it is right before (and without) JavaScript. The main button is
     "Add to quote" (S4): the chosen configuration + period become one Quote List line (shopSaasCalc.addToQuote() →
     QuoteHub::addSaas(); the buy box and phone bar buttons ask through the event shop-saas-add). wire:ignore: Livewire never resets what was chosen.
     A product page opened as ?preset=<key>&months=<n> (the home banner's "Calculate") starts from that preset/period. --}}
@use('App\Services\Shop\SaasShowcase')
@php
    $calcId = 'sc';
    $quote = $saas['quote'];
    $values = $quote['values'];
    $config = [
        'id' => $calcId,
        'productId' => $product->id,
        'resources' => $saas['resources'],
        'periods' => $saas['periods'],
        'presets' => $saas['presets'],
        'vatRate' => $saas['vat_rate'],
        'values' => $values,
        'months' => $quote['months'],
        'locale' => app()->getLocale(),
        'readUrl' => true,
        'strings' => SaasShowcase::strings(),
    ];
    $fmt = fn ($value) => SaasShowcase::number($value);
    $money = fn ($amount) => SaasShowcase::money($amount);
    $presetOn = fn (array $preset): bool => collect($preset['values'])->every(fn ($value, $key) => ($values[$key] ?? null) === $value);
    $lineAmount = function (array $resource) use ($values): int {
        $value = $values[$resource['key']];

        return match ($resource['type']) {
            'range' => $resource['price'] * $value,
            'toggle' => $value ? $resource['price'] : 0,
            default => (int) (collect($resource['options'])->firstWhere('code', $value)['price'] ?? 0),
        };
    };
    $lineLabel = function (array $resource) use ($values, $fmt): string {
        $value = $values[$resource['key']];

        return match ($resource['type']) {
            'range' => __('shop.saas.line_range', ['label' => $resource['label'], 'value' => $fmt($value).' '.SaasShowcase::unit($resource['unit']['code'], $value)]),
            'toggle' => $resource['label'],
            default => __('shop.saas.line_option', ['label' => $resource['label'], 'option' => collect($resource['options'])->firstWhere('code', $value)['label'] ?? '']),
        };
    };
    $periodPlain = trans_choice('saas.period', $quote['months'], ['count' => $quote['months']]);
@endphp
<section class="pdp-sec sc" id="shop-sec-calc" aria-labelledby="shop-h-calc" wire:ignore x-data="shopSaasCalc(@js($config))" @shop-saas-add.window="addToQuote()" data-shop-saas-calc>
    <h2 id="shop-h-calc">{{ __('shop.saas.calc_title') }}</h2>
    <p class="muted max-w-3xl">{{ __('shop.saas.calc_intro') }}</p>

    <div class="sc-layout">
        <div class="sc-main">
            @if ($saas['presets'] !== [])
                <div class="sc-card">
                    <div class="sc-presets" role="group" aria-labelledby="{{ $calcId }}-pre-h">
                        <h3 class="sc-label" id="{{ $calcId }}-pre-h">{{ __('shop.saas.presets') }}</h3>
                        <div class="chips">
                            @foreach ($saas['presets'] as $preset)
                                <button type="button" class="chip sc-preset" data-saas-preset="{{ $preset['key'] }}"
                                        aria-pressed="{{ $presetOn($preset) ? 'true' : 'false' }}" :aria-pressed="isPreset(@js($preset['key'])) ? 'true' : 'false'"
                                        @click="applyPreset(@js($preset['key']))">{{ $preset['label'] }}</button>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif

            <div class="sc-card">
                <h3 class="sc-h">{{ __('shop.saas.resources') }}</h3>
                @foreach ($saas['resources'] as $resource)
                    @php
                        $key = $resource['key'];
                        $rid = "{$calcId}-{$key}";
                        $value = $values[$key];
                        $hintId = $resource['hint'] ? "{$rid}-h" : null;
                    @endphp
                    @if ($resource['type'] === 'range')
                        @php
                            $unitOne = SaasShowcase::unit($resource['unit']['code'], 1);
                            $span = max(1, $resource['max'] - $resource['min']);
                            $pct = round(($value - $resource['min']) / $span * 100, 2);
                        @endphp
                        <div class="sc-row" data-saas-resource="{{ $key }}" data-saas-type="range">
                            <div class="sc-top">
                                <label class="sc-label" for="{{ $rid }}-n" id="{{ $rid }}-l">{{ $resource['label'] }}</label>
                                <span class="sc-price">{{ __('shop.saas.per_unit', ['price' => $money($resource['price']), 'unit' => $unitOne]) }}</span>
                            </div>
                            @if ($hintId)
                                <span class="sc-hint" id="{{ $hintId }}">{{ $resource['hint'] }}</span>
                            @endif
                            <div class="sc-ctl">
                                <input type="range" class="sc-range" id="{{ $rid }}-r" min="{{ $resource['min'] }}" max="{{ $resource['max'] }}" step="{{ $resource['step'] }}"
                                       value="{{ $value }}" :value="values[@js($key)]" @input="setValue(@js($key), $event.target.value)"
                                       style="--pct: {{ $pct }}%" :style="`--pct: ${pct(@js($key))}%`"
                                       aria-labelledby="{{ $rid }}-l" aria-describedby="{{ $rid }}-lim{{ $hintId ? ' '.$hintId : '' }}"
                                       aria-valuetext="{{ $fmt($value) }} {{ SaasShowcase::unit($resource['unit']['code'], $value) }}" :aria-valuetext="valueText(@js($key))">
                                <div class="sc-num">
                                    <div class="sc-qty" role="group" aria-label="{{ __('shop.saas.exact', ['label' => $resource['label']]) }}">
                                        <button type="button" @click="stepBy(@js($key), -1)"
                                                aria-label="{{ __('shop.saas.decrease', ['label' => $resource['label'], 'step' => $fmt($resource['step']).' '.SaasShowcase::unit($resource['unit']['code'], $resource['step'])]) }}">−</button>
                                        <input type="text" inputmode="numeric" autocomplete="off" id="{{ $rid }}-n" value="{{ $value }}" :value="values[@js($key)]"
                                               @input="typed(@js($key), $event.target)" @change="commit(@js($key), $event.target)" @keydown.enter.prevent="commit(@js($key), $event.target)"
                                               aria-describedby="{{ $rid }}-lim {{ $rid }}-note">
                                        <button type="button" @click="stepBy(@js($key), 1)"
                                                aria-label="{{ __('shop.saas.increase', ['label' => $resource['label'], 'step' => $fmt($resource['step']).' '.SaasShowcase::unit($resource['unit']['code'], $resource['step'])]) }}">+</button>
                                    </div>
                                    <span class="sc-unit" aria-hidden="true" x-text="unitFor(@js($key))">{{ SaasShowcase::unit($resource['unit']['code'], $value) }}</span>
                                </div>
                            </div>
                            <p class="sc-lim" id="{{ $rid }}-lim">{{ __('shop.saas.limits', ['min' => $fmt($resource['min']), 'max' => $fmt($resource['max']), 'step' => $fmt($resource['step'])]) }}</p>
                            <p class="sc-note" id="{{ $rid }}-note" aria-live="polite" x-text="notes[@js($key)] ?? ''"></p>
                        </div>
                    @elseif ($resource['type'] === 'toggle')
                        <div class="sc-row" data-saas-resource="{{ $key }}" data-saas-type="toggle">
                            <label class="sc-switch" for="{{ $rid }}">
                                <input type="checkbox" role="switch" id="{{ $rid }}" x-model="values[@js($key)]" @checked($value)
                                       aria-labelledby="{{ $rid }}-l" aria-describedby="{{ $rid }}-p{{ $hintId ? ' '.$hintId : '' }}">
                                <span class="sw" aria-hidden="true"></span>
                                <span class="sc-sw-t">
                                    <span class="sc-label" id="{{ $rid }}-l">{{ $resource['label'] }}</span>
                                    @if ($hintId)
                                        <span class="sc-hint" id="{{ $hintId }}">{{ $resource['hint'] }}</span>
                                    @endif
                                    <span class="sc-sw-state" aria-hidden="true" x-text="values[@js($key)] ? @js(__('shop.saas.on')) : @js(__('shop.saas.off'))">{{ $value ? __('shop.saas.on') : __('shop.saas.off') }}</span>
                                </span>
                                <span class="sc-price" id="{{ $rid }}-p">{{ __('shop.saas.add_on', ['price' => $money($resource['price'])]) }}</span>
                            </label>
                        </div>
                    @elseif (count($resource['options']) > 4)
                        <div class="sc-row" data-saas-resource="{{ $key }}" data-saas-type="select">
                            <label class="sc-label" for="{{ $rid }}">{{ $resource['label'] }}</label>
                            @if ($hintId)
                                <span class="sc-hint" id="{{ $hintId }}">{{ $resource['hint'] }}</span>
                            @endif
                            <select class="input sc-select" id="{{ $rid }}" x-model="values[@js($key)]" @if ($hintId) aria-describedby="{{ $hintId }}" @endif>
                                @foreach ($resource['options'] as $option)
                                    <option value="{{ $option['code'] }}" @selected($option['code'] === $value)>{{ $option['label'] }}{{ $option['price'] ? ' ('.__('shop.saas.add_on', ['price' => $money($option['price'])]).')' : '' }}</option>
                                @endforeach
                            </select>
                        </div>
                    @else
                        <fieldset class="sc-row sc-opts" data-saas-resource="{{ $key }}" data-saas-type="select" @if ($hintId) aria-describedby="{{ $hintId }}" @endif>
                            <legend class="sc-label">{{ $resource['label'] }}</legend>
                            @if ($hintId)
                                <span class="sc-hint" id="{{ $hintId }}">{{ $resource['hint'] }}</span>
                            @endif
                            <div class="sc-choices">
                                @foreach ($resource['options'] as $option)
                                    <label class="sc-choice">
                                        <input type="radio" name="{{ $rid }}" value="{{ $option['code'] }}" x-model="values[@js($key)]" @checked($option['code'] === $value)>
                                        <span><strong>{{ $option['label'] }}</strong><span>{{ $option['price'] ? __('shop.saas.add_on', ['price' => $money($option['price'])]) : __('shop.saas.included') }}</span></span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endif
                @endforeach
            </div>

            <div class="sc-card">
                @include('livewire.shop.partials.saas-periods', ['calcId' => $calcId, 'periods' => $saas['periods'], 'months' => $quote['months']])
            </div>
        </div>

        <aside class="sc-sum" aria-labelledby="{{ $calcId }}-sum-h" data-saas-summary>
            <h3 id="{{ $calcId }}-sum-h">{{ __('shop.saas.summary') }}</h3>
            <ul class="sc-lines" aria-label="{{ __('shop.saas.lines') }}">
                @foreach ($saas['resources'] as $resource)
                    <li @if ($resource['type'] === 'toggle') x-show="values[@js($resource['key'])]" @if (! $values[$resource['key']]) style="display: none" @endif @endif>
                        <span x-text="lineLabel(@js($resource['key']))">{{ $lineLabel($resource) }}</span>
                        <span x-text="money(lineAmount(@js($resource['key'])))">{{ $money($lineAmount($resource)) }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="sc-sum-row"><span>{{ __('shop.saas.before') }}</span><span x-text="money(quote.before)">{{ $money($quote['monthly_before_discount']) }}</span></div>
            <div class="sc-sum-row sc-disc" x-show="quote.discount > 0" @if ($quote['discount'] === 0) style="display: none" @endif>
                <span x-text="discountLabel()">{{ __('shop.saas.discount') }}: {{ SaasShowcase::periodText($quote['months'], $quote['discount']) }}</span>
                <span x-text="'−' + money(quote.before - quote.monthly)">−{{ $money($quote['monthly_before_discount'] - $quote['monthly_price']) }}</span>
            </div>
            <div class="sc-sum-row sc-month"><span>{{ __('shop.saas.monthly') }}</span><strong data-saas-monthly x-text="money(quote.monthly)">{{ $money($quote['monthly_price']) }}</strong></div>
            <div class="sc-sum-total">
                <span><span x-text="totalLabel()">{{ __('shop.saas.total', ['period' => $periodPlain]) }}</span> <span class="sc-est">{{ __('shop.saas.estimate_tag') }}</span></span>
                <strong data-saas-total x-text="money(quote.total)">{{ $money($quote['total']) }}</strong>
            </div>
            <div class="sc-sum-row"><span>{{ __('shop.saas.vat', ['rate' => \App\Services\Shop\ProductSpecs::formatNumber((float) $saas['vat_rate'])]) }}</span><span data-saas-vat x-text="money(quote.vat)">{{ $money($quote['vat_amount']) }}</span></div>
            <p class="sc-cfgline"><span class="caption">{{ __('shop.saas.configuration') }}:</span> <span data-saas-config x-text="configText()">{{ $quote['configuration'] }}</span></p>
            <button type="button" class="btn btn-primary btn-block btn-wrap" @click="addToQuote()" :aria-disabled="$store.quote.busy ? 'true' : 'false'" data-saas-add>
                <x-shop.icon name="list" />{{ __('shop.product.add_to_quote') }}
            </button>
            <p class="caption m-0">{{ __('shop.quote_add.saas_note') }}</p>
            <p class="in-quote m-0" x-show="$store.quote.has({{ (int) $product->id }})" @unless (app(\App\Services\Shop\QuoteList::class)->contains($product->id)) style="display: none" @endunless>
                <span class="ok"><x-shop.icon name="check" class="ic ic-sm" />{{ __('shop.quote_add.in_list') }}</span>
                <a class="link" href="{{ route('shop.quote') }}">{{ __('shop.quote_add.open') }}</a>
            </p>
            <p class="caption m-0">{{ __('shop.saas.note') }}</p>
            <p class="sr-only" aria-live="polite" x-text="announced"></p>
        </aside>
    </div>
</section>
