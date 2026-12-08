{{-- Consumables finder (mockup screens 5a, 5b; App\Livewire\Shop\Finder). Plain GET forms: every state is a URL. --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@php
    $fmt = fn ($value) => \App\Services\Shop\ProductSpecs::formatNumber((float) $value);
    $isModel = $mode === \App\Livewire\Shop\Finder::MODE_MODEL;
    $isLabels = $mode === \App\Livewire\Shop\Finder::MODE_LABELS;
@endphp
<div class="wrap pb-12">
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        <span aria-hidden="true">/</span><span aria-current="page">{{ $title }}</span>
    </nav>

    <div class="page-head">
        <h1 id="shop-finder-title">{{ $title }}</h1>
        <nav class="chips" aria-label="{{ __('shop.finder.tabs') }}">
            <a @class(['chip', 'is-on' => $isModel]) href="{{ route('shop.find') }}" @if ($isModel) aria-current="page" @endif>{{ __('shop.finder.tab_model') }}</a>
            <a @class(['chip', 'is-on' => $isLabels]) href="{{ route('shop.find.labels') }}" @if ($isLabels) aria-current="page" @endif>{{ __('shop.finder.labels_link') }}</a>
            <a @class(['chip', 'is-on' => $mode === 'ribbons']) href="{{ route('shop.find.ribbons') }}" @if ($mode === 'ribbons') aria-current="page" @endif>{{ __('shop.finder.ribbons_link') }}</a>
        </nav>
    </div>

    @if ($isModel)
        {{-- 5a: by printer model --}}
        <div class="form-card">
            <x-shop.search-box id="shop-finder-model" :models="true" class="search-box-page" name="model" :value="$model" :action="route('shop.find')"
                               :label="__('shop.finder.model_label')" :placeholder="__('shop.finder.model_placeholder')" :button="__('shop.finder.submit')"
                               describedby="shop-finder-model-hint" />
            <p class="caption mt-2 mb-0" id="shop-finder-model-hint">{{ __('shop.finder.model_hint') }}</p>
            @if ($popular->isNotEmpty())
                <div class="quick">
                    <span class="caption">{{ __('shop.finder.popular') }}</span>
                    @foreach ($popular as $printerProduct)
                        <a class="chip" href="{{ route('shop.find', ['model' => $printerProduct->name]) }}" wire:key="pop-{{ $printerProduct->id }}">{{ $printerProduct->name }}</a>
                    @endforeach
                </div>
            @endif
        </div>

        @if ($resolved !== null)
            @php($found = collect($groups)->sum(fn ($group) => $group['products']->count()))
            <div class="found-model" data-shop-found-model>
                <span class="ic-wrap"><x-shop.icon :name="$printerSpec ? 'lprinter' : 'parts'" /></span>
                <div class="t">
                    <strong>{{ $resolved['name'] }}</strong>
                    <span>{{ trans_choice('shop.finder.found_count', $found) }}@if (! $resolved['product']) · {{ __('shop.finder.not_sold') }}@endif</span>
                </div>
                @if ($resolved['product'])
                    <a class="btn btn-on-dark" href="{{ route('shop.product', $resolved['product']) }}">{{ __('shop.finder.device_page') }}</a>
                @endif
            </div>

            @if ($printerSpec)
                @include('livewire.shop.partials.printer-media', ['printer' => $printerSpec])
                <div class="finder-links"><a class="btn btn-ghost btn-sm" href="{{ route('shop.find.labels', ['printer' => $resolved['product']->slug]) }}">{{ __('shop.finder.size_for_printer') }}</a></div>
            @endif
        @elseif ($choices !== [])
            <div class="form-card" data-shop-model-choices>
                <h2 class="text-xl">{{ __('shop.finder.which_model') }}</h2>
                <div class="chips">
                    @foreach ($choices as $choice)
                        <a class="chip" href="{{ route('shop.find', ['model' => $choice['name']]) }}" wire:key="choice-{{ $choice['key'] }}">{{ $choice['name'] }}</a>
                    @endforeach
                </div>
            </div>
        @elseif ($model !== '')
            <div class="empty" data-shop-model-not-found>
                <x-shop.icon name="search" />
                <h2 class="mt-2.5 text-xl">{{ __('shop.finder.not_found_title', ['model' => $model]) }}</h2>
                <p class="muted">{{ __('shop.finder.not_found_text') }}</p>
                <div class="flex flex-wrap justify-center gap-2.5">
                    <a class="btn btn-secondary" href="{{ route('shop.find.labels') }}">{{ __('shop.search_page.by_size') }}</a>
                    <a class="btn btn-dark" href="tel:+{{ $storefront->phoneDigits() }}">{{ __('shop.product.call', ['phone' => $storefront->phoneDisplay()]) }}</a>
                    <button type="button" class="btn btn-secondary" aria-haspopup="dialog" aria-controls="shop-offer-modal" data-shop-open="offer" data-shop-prefill="{{ __('forms.offer.prefill_model', ['model' => $model]) }}">{{ __('shop.cta.offer') }}</button>
                </div>
            </div>
        @endif
    @else
        {{-- 5b: labels / ribbons by size --}}
        <form class="form-card param-form" method="get" action="{{ $isLabels ? route('shop.find.labels') : route('shop.find.ribbons') }}" novalidate>
            <div class="param-grid">
                @if ($isLabels)
                    <div class="field">
                        <label for="pf-w">{{ __('shop.finder.label_width') }}</label>
                        <input class="input" id="pf-w" name="w" inputmode="decimal" autocomplete="off" placeholder="58" value="{{ $w }}" aria-describedby="pf-hint @isset($problems['w']) pf-w-error @endisset" @isset($problems['w']) aria-invalid="true" @endisset>
                        @isset($problems['w'])<p class="field-error" id="pf-w-error">{{ $problems['w'] }}</p>@endisset
                    </div>
                    <div class="field">
                        <label for="pf-h">{{ __('shop.finder.label_height') }}</label>
                        <input class="input" id="pf-h" name="h" inputmode="decimal" autocomplete="off" placeholder="40" value="{{ $h }}" aria-describedby="pf-hint @isset($problems['h']) pf-h-error @endisset" @isset($problems['h']) aria-invalid="true" @endisset>
                        @isset($problems['h'])<p class="field-error" id="pf-h-error">{{ $problems['h'] }}</p>@endisset
                    </div>
                    <div class="field">
                        <label for="pf-core">{{ __('shop.finder.core') }}</label>
                        <select class="input" id="pf-core" name="core" @isset($problems['core']) aria-invalid="true" aria-describedby="pf-core-error" @endisset>
                            <option value="">{{ __('shop.finder.any') }}</option>
                            @foreach ($cores as $coreOption)
                                <option value="{{ \App\Services\Shop\ProductSpecs::canonical($coreOption, \App\Enums\AttributeType::Number) }}" @selected($core !== '' && abs((float) str_replace(',', '.', $core) - $coreOption) < 0.05)>{{ $fmt($coreOption) }}</option>
                            @endforeach
                        </select>
                        @isset($problems['core'])<p class="field-error" id="pf-core-error">{{ $problems['core'] }}</p>@endisset
                    </div>
                    <div class="field">
                        <label for="pf-mat">{{ __('shop.finder.material') }}</label>
                        <select class="input" id="pf-mat" name="mat">
                            <option value="">{{ __('shop.finder.any') }}</option>
                            @foreach ($materials as $material)
                                <option value="{{ $material->value }}" @selected($mat === $material->value)>{{ $material->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                @else
                    <div class="field">
                        <label for="pf-w">{{ __('shop.finder.ribbon_width') }}</label>
                        <input class="input" id="pf-w" name="w" inputmode="decimal" autocomplete="off" placeholder="110" value="{{ $w }}" aria-describedby="pf-hint @isset($problems['w']) pf-w-error @endisset" @isset($problems['w']) aria-invalid="true" @endisset>
                        @isset($problems['w'])<p class="field-error" id="pf-w-error">{{ $problems['w'] }}</p>@endisset
                    </div>
                    <div class="field">
                        <label for="pf-type">{{ __('shop.finder.ribbon_type') }}</label>
                        <select class="input" id="pf-type" name="type">
                            <option value="">{{ __('shop.finder.any') }}</option>
                            @foreach ($types as $ribbonType)
                                <option value="{{ $ribbonType->value }}" @selected($type === $ribbonType->value)>{{ $ribbonType->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="pf-wind">{{ __('shop.finder.winding') }}</label>
                        <select class="input" id="pf-wind" name="wind">
                            <option value="">{{ __('shop.finder.any') }}</option>
                            @foreach ($windings as $winding)
                                <option value="{{ $winding->value }}" @selected($wind === $winding->value)>{{ $winding->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="field field-wide">
                    <label for="pf-printer">{{ __('shop.finder.printer') }}</label>
                    <select class="input" id="pf-printer" name="printer">
                        <option value="">{{ __('shop.finder.any_printer') }}</option>
                        @foreach ($printers as $printerOption)
                            <option value="{{ $printerOption->slug }}" @selected($printer === $printerOption->slug)>{{ $printerOption->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <p class="caption" id="pf-hint">{{ $isLabels ? __('shop.finder.size_hint') : __('shop.finder.ribbon_hint') }}</p>
            <button type="submit" class="btn btn-primary">{{ __('shop.finder.submit') }}</button>
        </form>

        @if ($problems !== [])
            <div class="err-summary" tabindex="-1" data-shop-finder-errors x-data x-init="$el.focus()" aria-labelledby="pf-errors-title">
                <h2 id="pf-errors-title">{{ __('shop.finder.check_title') }}</h2>
                <ul>
                    @foreach ($problems as $field => $problem)
                        <li><a href="#pf-{{ $field }}">{{ $problem }}</a></li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($chips !== [] && $problems === [])
            <div class="chips mt-4" role="group" aria-label="{{ __('shop.finder.params') }}">
                @foreach ($chips as $chip)
                    <span class="pill pill-muted pill-lg">{{ $chip }}</span>
                @endforeach
            </div>
        @endif

        @if ($printerSpec)
            <div class="mt-4">
                @include('livewire.shop.partials.printer-media', ['printer' => $printerSpec])
            </div>
            @if (! $isLabels && ! $printerSpec->takesRibbon())
                <p class="muted" data-shop-no-ribbon>{{ __('shop.finder.no_ribbon_printer', ['printer' => $printerProduct->name]) }}</p>
            @endif
        @endif

        @if (! $searched && $problems === [])
            <p class="muted mt-4">{{ __('shop.finder.no_params') }}</p>
        @endif
    @endif

    @foreach ($groups as $group)
        <section class="finder-group" aria-labelledby="shop-finder-{{ $group['key'] }}" data-finder-group="{{ $group['key'] }}" wire:key="group-{{ $group['key'] }}">
            <div class="group-h"><h2 id="shop-finder-{{ $group['key'] }}">{{ $group['title'] }}</h2><span class="pill pill-muted">{{ trans_choice('shop.finder.count', $group['products']->count()) }}</span></div>
            @if ($group['products']->isNotEmpty())
                <div class="pgrid cols-4">
                    @foreach ($group['products'] as $item)
                        <x-shop.product-card :product="$item" :card="$cards[$item->id]" :note="$group['notes'][$item->id] ?? null" wire:key="{{ $group['key'] }}-{{ $item->id }}" />
                    @endforeach
                </div>
            @else
                <p class="muted">{{ __('shop.finder.group_empty') }}</p>
            @endif
        </section>
    @endforeach

    @if ($isLabels && ($searched ?? false) && collect($groups)->every(fn ($group) => $group['products']->isEmpty()))
        <div class="cta-strip mt-6" data-shop-finder-nothing>
            <x-shop.icon name="label" />
            <p><strong>{{ __('shop.finder.nothing_title') }}</strong> {{ __('shop.finder.nothing_text') }}</p>
            <a class="btn btn-dark" href="tel:+{{ $storefront->phoneDigits() }}">{{ __('shop.product.call', ['phone' => $storefront->phoneDisplay()]) }}</a>
            <a class="btn btn-secondary" href="{{ route('shop.custom', array_filter(['roll' => is_numeric(str_replace(',', '.', $w)) ? \App\Services\Shop\ProductSpecs::formatNumber(\App\Models\LabelSpec::rollWidthFor((float) str_replace(',', '.', $w))) : null, 'h' => $h, 'core' => $core, 'mat' => $mat])) }}" data-shop-nav="custom">{{ __('shop.label_widget.order') }}</a>
        </div>
    @endif

    @if ($groups !== [])
        <p class="caption mt-6">{{ __('shop.footer.prices_note') }}</p>
    @endif
</div>
