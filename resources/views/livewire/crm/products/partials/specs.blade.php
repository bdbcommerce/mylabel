{{--
    Product page: the category's spec values (product_attribute_values) and the typed label printer / label roll /
    ribbon / receipt-roll specs. A typed section shows when the product has it or its category uses its fields; emptying
    every field removes it. The label width is computed from the roll width and columns (LabelSpec), never typed.
    S11b: label / ribbon / receipt fields are drawing inputs, so they update the "Drawn images" preview live (selects
    .live, text .live.blur); empty diameters show the calculated value or what is missing.
--}}
@php
    $specAttributes = $this->specAttributes;
    $typedSections = $this->typedSections;
    $enumOptions = fn (string $class) => collect($class::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()])->all();
    $drawingTypes = ['label', 'ribbon', 'receipt'];
@endphp
<section class="{{ $cardClass }}" aria-labelledby="product-specs-title" data-specs>
    <div class="{{ $cardHead }}">
        <h2 id="product-specs-title" class="text-[15px] font-bold">{{ __('products.specs.title') }}</h2>
        <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('products.specs.hint') }}</p>
    </div>
    <div class="{{ $cardBody }}">
        @if ($categoryId === '')
            <p class="text-sm text-ink-soft" data-specs-no-category>{{ __('products.specs.choose_category') }}</p>
        @elseif ($specAttributes->isEmpty())
            <p class="text-sm text-ink-soft" data-specs-none>{{ __('products.specs.none') }}</p>
        @else
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($specAttributes as $attribute)
                    @php($key = "specs.{$attribute->id}")
                    @php($label = $attribute->label().($attribute->unit ? ', '.$attribute->unit : ''))
                    <div wire:key="spec-{{ $attribute->id }}" data-spec-field="{{ $attribute->key }}" @class(['sm:col-span-2' => $attribute->type === \App\Enums\AttributeType::Multiselect])>
                        @switch($attribute->type)
                            @case(\App\Enums\AttributeType::Multiselect)
                                <fieldset id="{{ $fieldId($key) }}" tabindex="-1">
                                    <legend class="{{ $labelClass }}">{{ $label }}</legend>
                                    <div class="flex flex-wrap gap-x-4">
                                        @foreach ($attribute->options ?? [] as $option)
                                            <label class="{{ $checkLabel }}" wire:key="spec-{{ $attribute->id }}-{{ $option['value'] }}">
                                                <input type="checkbox" wire:model="{{ $key }}" value="{{ $option['value'] }}" @disabled($disabled) class="size-4 accent-primary">
                                                {{ $attribute->optionLabel((string) $option['value']) }}
                                            </label>
                                        @endforeach
                                    </div>
                                </fieldset>
                                @break
                            @case(\App\Enums\AttributeType::Select)
                            @case(\App\Enums\AttributeType::Boolean)
                                <label for="{{ $fieldId($key) }}" class="{{ $labelClass }}">{{ $label }}</label>
                                <select id="{{ $fieldId($key) }}" wire:model="{{ $key }}" @disabled($disabled) {{ $invalid($key) }} class="{{ $inputClass }} cursor-pointer">
                                    <option value="">{{ __('products.specs.unknown') }}</option>
                                    @if ($attribute->type === \App\Enums\AttributeType::Boolean)
                                        <option value="1">{{ __('products.specs.yes') }}</option>
                                        <option value="0">{{ __('products.specs.no') }}</option>
                                    @else
                                        @foreach ($attribute->options ?? [] as $option)
                                            <option value="{{ $option['value'] }}" wire:key="spec-{{ $attribute->id }}-{{ $option['value'] }}">{{ $attribute->optionLabel((string) $option['value']) }}</option>
                                        @endforeach
                                    @endif
                                </select>
                                @break
                            @default
                                <label for="{{ $fieldId($key) }}" class="{{ $labelClass }}">{{ $label }}</label>
                                <input id="{{ $fieldId($key) }}" type="text" wire:model="{{ $key }}" @disabled($disabled) {{ $invalid($key) }}
                                       @if ($attribute->type === \App\Enums\AttributeType::Number) inputmode="decimal" @endif class="{{ $inputClass }}">
                        @endswitch
                        @error($key)<p id="{{ $fieldId($key) }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                        @error($key.'.*')<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
        @endif

        @foreach ($typedSections as $type)
            <fieldset class="rounded-[11px] border border-line px-3.5 pt-2 pb-3.5" wire:key="typed-{{ $type }}" data-typed-spec="{{ $type }}">
                <legend class="px-1 text-sm font-bold">{{ __("products.typed.{$type}.title") }}</legend>
                <p class="mb-3 text-[12.5px] text-ink-soft">{{ __('products.specs.typed_hint') }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach (\App\Livewire\Crm\Products\Form::TYPED_FIELDS[$type] as $field => [$kind, $required])
                        @php($key = "{$type}.{$field}")
                        @php($live = in_array($type, $drawingTypes, true))
                        @php($hint = match ($key) {
                            'label.roll_diameter_mm', 'ribbon.roll_diameter_mm' => $this->diameterHint($type),
                            'receipt.outer_diameter_mm' => $this->diameterHint('receipt'),
                            'receipt.length_m' => $this->receiptLengthHint(),
                            'receipt.core_mm' => __('products.typed.receipt.core_hint'),
                            default => null,
                        })
                        <div wire:key="typed-{{ $type }}-{{ $field }}">
                            @if ($kind === 'windings')
                                <fieldset id="{{ $fieldId($key) }}" tabindex="-1">
                                    <legend class="{{ $labelClass }}">{{ __("products.typed.{$type}.{$field}") }}</legend>
                                    <div class="flex flex-wrap gap-x-4">
                                        @foreach (\App\Enums\RibbonWinding::cases() as $winding)
                                            <label class="{{ $checkLabel }}">
                                                <input type="checkbox" wire:model="{{ $key }}" value="{{ $winding->value }}" @disabled($disabled) class="size-4 accent-primary"> {{ $winding->label() }}
                                            </label>
                                        @endforeach
                                    </div>
                                </fieldset>
                            @elseif (enum_exists($kind))
                                <label for="{{ $fieldId($key) }}" class="{{ $labelClass }}">{{ __("products.typed.{$type}.{$field}") }}</label>
                                <select id="{{ $fieldId($key) }}" @if ($key === 'printer.print_method' || $live) wire:model.live="{{ $key }}" @else wire:model="{{ $key }}" @endif @disabled($disabled) {{ $invalid($key) }} class="{{ $inputClass }} cursor-pointer">
                                    @unless (isset(\App\Livewire\Crm\Products\Form::TYPED_DEFAULTS[$type][$field]))
                                        <option value="">{{ __('products.form.none') }}</option>
                                    @endunless
                                    @foreach ($enumOptions($kind) as $value => $optionLabel)
                                        <option value="{{ $value }}">{{ $optionLabel }}</option>
                                    @endforeach
                                </select>
                            @elseif ($key === 'label.columns')
                                <label for="{{ $fieldId($key) }}" class="{{ $labelClass }}">{{ __("products.typed.{$type}.{$field}") }}</label>
                                <select id="{{ $fieldId($key) }}" wire:model.live="{{ $key }}" @disabled($disabled) {{ $invalid($key) }} class="{{ $inputClass }} cursor-pointer">
                                    @foreach (range(config('shop.label_geometry.min_columns'), config('shop.label_geometry.max_columns')) as $columns)
                                        <option value="{{ $columns }}">{{ $columns }}</option>
                                    @endforeach
                                </select>
                            @else
                                <label for="{{ $fieldId($key) }}" class="{{ $labelClass }}">{{ __("products.typed.{$type}.{$field}") }}</label>
                                <input id="{{ $fieldId($key) }}" type="text" inputmode="{{ $kind === 'integer' ? 'numeric' : 'decimal' }}"
                                       @if ($key === 'label.roll_width_mm' || $live) wire:model.live.blur="{{ $key }}" @else wire:model="{{ $key }}" @endif
                                       @disabled($disabled) {{ $invalid($key) }} class="{{ $inputClass }}">
                                @if ($kind === 'cores')<p class="{{ $hintClass }}">{{ __('products.typed.printer.cores_hint') }}</p>@endif
                            @endif
                            @if ($hint)<p class="{{ $hintClass }}" data-drawing-hint="{{ $key }}">{{ $hint }}</p>@endif
                            @if ($type === 'printer' && str_starts_with($field, 'ribbon_') && $field !== 'ribbon_windings' && $loop->index === 6)
                                <p class="{{ $hintClass }}">{{ __('products.typed.printer.ribbon_hint') }}</p>
                            @endif
                            @error($key)<p id="{{ $fieldId($key) }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                        </div>

                        @if ($key === 'label.columns')
                            <div class="flex items-end sm:col-span-1" wire:key="typed-label-width">
                                <p class="rounded-[11px] bg-canvas px-3 py-2 text-[13px]" role="status" data-label-width>
                                    {{ $labelWidth !== null ? __('products.specs.label_width', ['width' => rtrim(rtrim(number_format($labelWidth, 1, '.', ''), '0'), '.')]) : __('products.specs.label_width_unknown') }}
                                </p>
                            </div>
                        @endif
                    @endforeach
                </div>
            </fieldset>
        @endforeach
    </div>
</section>
