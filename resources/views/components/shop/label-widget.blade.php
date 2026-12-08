@props(['variant' => 'banner', 'id' => 'lw', 'cores' => [], 'values' => [], 'serverErrors' => []])
{{-- Custom-label widget (S2, user 2026-10-31; mockup "lbl-banner" / "lbl-compact"): roll width, label height, labels
     across (1–6), core and material, with a live to-scale preview following config('shop.label_geometry') (liner
     yellow, labels white in every theme). "Find this size in stock" opens the label finder (/find/labels) with ONE
     label's width (worked out from the roll width and columns), the height, core and material; "Order a custom print"
     opens the custom-label page (/custom, S5) with the size it holds (?roll=&h=&cols=&core=&mat=). Checked in the browser by Alpine shopLabelWidget
     (resources/js/shop.js); errors go to a linked summary that takes focus plus aria-invalid / aria-describedby on the
     field, as in the finder.
     $variant: banner (home page: a calm white band with the full widget, redesign 2026-12), compact (label and ribbon
     category pages: a one-row strip, the widget behind "Enter a size" at every width — user 2026-12-07), small (label product pages: a strip, the widget
     behind "Enter a size"), form (the /custom page, S5: no own form, summary or buttons; every field is copied to the
     page's Livewire properties roll_width, label_height, columns, core, material, which the server checks on sending;
     $serverErrors = the server's messages by widget field, shown inline). $values: roll, height, columns, material,
     core (the product page passes its own roll). --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@php
    $geometry = config('shop.label_geometry');
    $rollMin = \App\Models\LabelSpec::rollWidthFor((float) $geometry['min_label_width_mm']);
    $rollMax = (float) \App\Services\Shop\ConsumablesFinder::LABEL_WIDTH_MAX;
    $heightMin = (float) \App\Services\Shop\ConsumablesFinder::LABEL_HEIGHT_MIN;
    $heightMax = (float) \App\Services\Shop\ConsumablesFinder::LABEL_HEIGHT_MAX;
    $fmt = fn ($value) => \App\Services\Shop\ProductSpecs::formatNumber((float) $value);
    $decimal = app()->getLocale() === 'en' ? '.' : ',';
    $input = fn ($value) => $value === null || $value === '' ? '' : str_replace('.', $decimal, (string) (float) $value);
    $coreValue = fn ($value) => \App\Services\Shop\ProductSpecs::canonical((float) $value, \App\Enums\AttributeType::Number);
    $values = array_merge(['roll' => 61, 'height' => 40, 'columns' => 1, 'material' => \App\Enums\LabelMaterial::Thermal->value, 'core' => null], $values);
    $coreOptions = collect($cores)->map(fn ($core) => (float) $core);
    if ($values['core'] !== null && ! $coreOptions->contains(fn ($core) => abs($core - (float) $values['core']) < 0.05)) {
        $coreOptions = $coreOptions->push((float) $values['core'])->sort()->values();
    }
    $config = [
        'id' => $id,
        'findUrl' => route('shop.find.labels'),
        'customUrl' => route('shop.custom'),
        'wire' => $variant === 'form',
        'errors' => (object) $serverErrors,
        'decimal' => $decimal,
        'geometry' => [
            'gap' => (float) $geometry['gap_across_mm'],
            'side' => (float) $geometry['side_margin_mm'],
            'rowGap' => (float) $geometry['row_gap_mm'],
            'minWidth' => (float) $geometry['min_label_width_mm'],
            'minColumns' => (int) $geometry['min_columns'],
            'maxColumns' => (int) $geometry['max_columns'],
        ],
        'limits' => ['rollMin' => $rollMin, 'rollMax' => $rollMax, 'heightMin' => $heightMin, 'heightMax' => $heightMax],
        'values' => [
            'roll' => $input($values['roll']),
            'height' => $input($values['height']),
            'columns' => (string) $values['columns'],
            'material' => (string) $values['material'],
            'core' => $values['core'] === null ? '' : $coreValue($values['core']),
        ],
        'strings' => [
            'outEmpty' => __('shop.label_widget.out_empty'),
            'outOne' => __('shop.label_widget.out_one', ['side' => $fmt($geometry['side_margin_mm'])]),
            'outMany' => __('shop.label_widget.out_many', ['gap' => $fmt($geometry['gap_across_mm']), 'side' => $fmt($geometry['side_margin_mm'])]),
            'outNarrow' => __('shop.label_widget.out_narrow', ['min' => $fmt($geometry['min_label_width_mm'])]),
            'previewLabel' => __('shop.label_widget.preview_label'),
            'roll' => __('shop.label_widget.roll'),
            'unit' => trim(__('shop.units.mm', ['value' => ''])),
            'errorRoll' => __('shop.label_widget.errors.roll_width', ['min' => $fmt($rollMin), 'max' => $fmt($rollMax)]),
            'errorHeight' => __('shop.label_widget.errors.height', ['min' => $fmt($heightMin), 'max' => $fmt($heightMax)]),
            'errorNarrow' => __('shop.label_widget.errors.narrow', ['min' => $fmt($geometry['min_label_width_mm'])]),
        ],
    ];
@endphp

@if ($variant === 'form')
    <div data-shop-label-widget="form">
@elseif ($variant === 'banner')
    <section class="lbl-banner" aria-labelledby="{{ $id }}-title" data-shop-label-widget="banner">
        <div class="wrap">
            <div>
                <p class="lbl-tag">{{ __('shop.label_widget.banner_tag') }}</p>
                <h2 id="{{ $id }}-title">{{ __('shop.label_widget.banner_title') }}</h2>
                <ul>
                    @foreach (__('shop.label_widget.banner_points') as $point)
                        <li>{{ $point }}</li>
                    @endforeach
                </ul>
            </div>
            <div class="lbl-card">
                <h3 class="lbl-card-title">{{ __('shop.label_widget.card_title') }}</h3>
@else
    <section @class(['lbl-strip', 'lbl-strip-compact' => $variant === 'compact', 'lbl-strip-small' => $variant === 'small'])
             aria-labelledby="{{ $id }}-title" data-shop-label-widget="{{ $variant }}" x-data="{ open: false }">
        <div class="lbl-strip-head">
            <span class="ic-wrap"><x-shop.icon name="label" /></span>
            <div class="lbl-strip-text">
                <h2 id="{{ $id }}-title">{{ $variant === 'compact' ? __('shop.label_widget.strip_title') : __('shop.label_widget.small_title') }}</h2>
                <p>{{ $variant === 'compact' ? __('shop.label_widget.strip_text') : __('shop.label_widget.small_text') }}</p>
            </div>
            <button type="button" class="btn btn-secondary btn-sm lbl-toggle" aria-expanded="false" :aria-expanded="open ? 'true' : 'false'"
                    aria-controls="{{ $id }}-body" @click="open = ! open">
                {{ __('shop.label_widget.open') }}<x-shop.icon name="chev" class="ic ic-sm lbl-chev" />
            </button>
        </div>
        <div class="lbl-body" id="{{ $id }}-body" :class="open && 'is-open'">
@endif

    @if ($variant === 'form')
    <div class="lw" x-data="shopLabelWidget(@js($config))" data-shop-label-form>
    @else
    <form class="lw" method="get" action="{{ route('shop.find.labels') }}" novalidate x-data="shopLabelWidget(@js($config))"
          @submit.prevent="find()" @input="recheck()" @change="recheck()" data-shop-label-form>
        <div class="err-summary" tabindex="-1" x-ref="summary" x-show="hasErrors()" x-cloak aria-labelledby="{{ $id }}-errors-title">
            <p class="err-summary-title" id="{{ $id }}-errors-title">{{ __('shop.label_widget.check_title') }}</p>
            <ul>
                <template x-for="key in errorKeys()" :key="key">
                    <li><a :href="'#{{ $id }}-' + key" @click.prevent="focusField(key)" x-text="errors[key]"></a></li>
                </template>
            </ul>
        </div>
    @endif

        <div class="lw-grid">
            <div class="lw-main">
                <div class="lc-fields">
                    <div class="field">
                        <label for="{{ $id }}-roll">{{ __('shop.label_widget.roll_width') }}</label>
                        <input class="input" id="{{ $id }}-roll" inputmode="decimal" autocomplete="off" x-model="roll" value="{{ $config['values']['roll'] }}"
                               aria-describedby="{{ $id }}-out" :aria-describedby="describedBy('roll')" :aria-invalid="errors.roll ? 'true' : null">
                        <p class="field-error" id="{{ $id }}-roll-error" x-show="errors.roll" x-text="errors.roll" x-cloak></p>
                    </div>
                    <div class="field">
                        <label for="{{ $id }}-height">{{ __('shop.label_widget.height') }}</label>
                        <input class="input" id="{{ $id }}-height" name="h" inputmode="decimal" autocomplete="off" x-model="height" value="{{ $config['values']['height'] }}"
                               :aria-describedby="describedBy('height', false)" :aria-invalid="errors.height ? 'true' : null">
                        <p class="field-error" id="{{ $id }}-height-error" x-show="errors.height" x-text="errors.height" x-cloak></p>
                    </div>
                    <div class="field">
                        <label for="{{ $id }}-columns">{{ __('shop.label_widget.columns') }}</label>
                        <select class="input" id="{{ $id }}-columns" x-model="columns" aria-describedby="{{ $id }}-out" :aria-describedby="describedBy('columns')"
                                :aria-invalid="errors.columns ? 'true' : null">
                            @for ($n = (int) $geometry['min_columns']; $n <= (int) $geometry['max_columns']; $n++)
                                <option value="{{ $n }}" @selected((int) $values['columns'] === $n)>{{ $n }}</option>
                            @endfor
                        </select>
                        <p class="field-error" id="{{ $id }}-columns-error" x-show="errors.columns" x-text="errors.columns" x-cloak></p>
                    </div>
                    <div class="field">
                        <label for="{{ $id }}-core">{{ __('shop.label_widget.core') }}</label>
                        <select class="input" id="{{ $id }}-core" name="core" x-model="core">
                            <option value="">{{ __('shop.label_widget.core_any') }}</option>
                            @foreach ($coreOptions as $core)
                                <option value="{{ $coreValue($core) }}" @selected($values['core'] !== null && abs($core - (float) $values['core']) < 0.05)>{{ $fmt($core) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field lc-wide">
                        <label for="{{ $id }}-material">{{ __('shop.label_widget.material') }}</label>
                        <select class="input" id="{{ $id }}-material" name="mat" x-model="material">
                            @foreach (\App\Enums\LabelMaterial::cases() as $material)
                                <option value="{{ $material->value }}" @selected($values['material'] === $material->value)>{{ $material->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <p class="lc-out" id="{{ $id }}-out" aria-live="polite" :class="isNarrow() && 'bad'" x-text="outText()"></p>
            </div>

            <div class="lw-side">
                <figure class="lbl-prev" data-shop-label-preview>
                    <div class="lbl-prev-svg" x-show="svg() !== ''" x-html="svg()"></div>
                    <p class="empty-prev" x-show="svg() === ''">{{ __('shop.label_widget.preview_empty') }}</p>
                    <figcaption :style="svg() === '' ? 'visibility: hidden' : ''" :aria-hidden="svg() === '' ? 'true' : null">{{ __('shop.label_widget.preview_caption') }}</figcaption>
                </figure>
                @if ($variant !== 'form')
                <input type="hidden" name="w" :value="findWidth()">
                <div class="lc-actions">
                    <button type="submit" class="btn btn-dark" data-shop-label-find><x-shop.icon name="search" />{{ __('shop.label_widget.find') }}</button>
                    <a class="btn btn-secondary" href="{{ route('shop.custom', array_filter(['roll' => $config['values']['roll'], 'h' => $config['values']['height'], 'cols' => $config['values']['columns'], 'core' => $config['values']['core'], 'mat' => $config['values']['material']], fn ($value) => $value !== '')) }}"
                       :href="customHref()" data-shop-label-order>
                        <x-shop.icon name="doc" />{{ __('shop.label_widget.order') }}
                    </a>
                </div>
                <p class="caption lc-note">{{ __('shop.label_widget.order_note', ['phone' => $storefront->phoneDisplay()]) }}</p>
                @endif
            </div>
        </div>
    @if ($variant === 'form')
    </div>
    @else
    </form>
    @endif

@if ($variant === 'form')
    </div>
@elseif ($variant === 'banner')
            </div>
        </div>
    </section>
@else
        </div>
    </section>
@endif
