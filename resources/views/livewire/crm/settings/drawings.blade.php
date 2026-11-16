{{--
    Settings → Drawings (S11b, admin): material thickness (µm) and core walls (mm) for the calculated roll diameter on
    the auto-drawn label / ribbon / receipt-roll images. All optional; empty = not set.
--}}
@php
    $inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500';
    $labelClass = 'mb-1 block text-sm font-semibold sm:text-[13px]';
    $errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg';
    $cardClass = 'overflow-hidden rounded-[14px] border border-line bg-white';
    $cardHead = 'border-b border-line px-4 py-3.5 sm:px-4.5';
    $fieldId = fn (string $key) => 'drawing-'.str_replace('.', '-', $key);
    $groups = [
        'label' => fn (string $key) => \App\Enums\LabelMaterial::from($key)->label(),
        'ribbon' => fn (string $key) => \App\Enums\RibbonType::from($key)->label(),
        'paper' => fn (string $key) => \App\Enums\PaperType::from($key)->label(),
    ];
@endphp
<div x-on:drawing-settings-failed.window="setTimeout(() => $el.querySelector('[data-error-summary]')?.focus(), 0)">
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.team') }} / {{ __('crm.nav.settings') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('products.drawings.settings.title') }}</h1>
    </div>

    <div class="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)]">
        @include('livewire.crm.settings.partials.nav', ['activePage' => 'drawings'])

        <form wire:submit="save" class="flex max-w-3xl min-w-0 flex-col gap-4 pb-24" novalidate>
            <p class="sr-only" role="status">{{ $saved }}</p>
            @if ($saved)
                <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-saved>{{ $saved }}</div>
            @endif

            @if ($errors->any())
                <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" data-error-summary>
                    <p class="font-semibold">{{ __('products.drawings.settings.fix_errors') }}</p>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach ($errors->keys() as $key)
                            <li><a href="#{{ $fieldId($key) }}" class="underline">{{ $errors->first($key) }}</a></li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <p class="text-[13px] text-ink-soft">{{ __('products.drawings.settings.intro') }}</p>

            @foreach ($groups as $group => $optionLabel)
                <section class="{{ $cardClass }}" aria-labelledby="drawing-group-{{ $group }}" data-thickness-group="{{ $group }}">
                    <div class="{{ $cardHead }}">
                        <h2 id="drawing-group-{{ $group }}" class="text-[15px] font-bold">{{ __("products.drawings.settings.groups.{$group}") }}</h2>
                        <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('products.drawings.settings.thickness_hint') }}</p>
                    </div>
                    <div class="grid gap-4 px-4 py-4 sm:grid-cols-3 sm:px-4.5">
                        @foreach (\App\Services\Products\Drawings\DrawingSettings::thicknessKeys()[$group] as $key)
                            @php($model = "thickness.{$group}.{$key}")
                            <div wire:key="drawing-{{ $group }}-{{ $key }}">
                                <label for="{{ $fieldId($model) }}" class="{{ $labelClass }}">{{ $optionLabel($key) }}, µm</label>
                                <input id="{{ $fieldId($model) }}" type="text" inputmode="decimal" wire:model="{{ $model }}" autocomplete="off"
                                       @error($model) aria-invalid="true" aria-describedby="{{ $fieldId($model) }}-error" @enderror class="{{ $inputClass }}">
                                @error($model)<p id="{{ $fieldId($model) }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach

            <section class="{{ $cardClass }}" aria-labelledby="drawing-walls" data-walls>
                <div class="{{ $cardHead }}">
                    <h2 id="drawing-walls" class="text-[15px] font-bold">{{ __('products.drawings.settings.walls') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('products.drawings.settings.walls_hint') }}</p>
                </div>
                <div class="grid gap-4 px-4 py-4 sm:grid-cols-3 sm:px-4.5">
                    @foreach (\App\Services\Products\Drawings\DrawingSettings::WALL_KINDS as $kind)
                        @php($model = "walls.{$kind}")
                        <div wire:key="drawing-wall-{{ $kind }}">
                            <label for="{{ $fieldId($model) }}" class="{{ $labelClass }}">{{ __("products.drawings.settings.wall_kinds.{$kind}") }}, mm</label>
                            <input id="{{ $fieldId($model) }}" type="text" inputmode="decimal" wire:model="{{ $model }}" autocomplete="off"
                                   @error($model) aria-invalid="true" aria-describedby="{{ $fieldId($model) }}-error" @enderror class="{{ $inputClass }}">
                            @error($model)<p id="{{ $fieldId($model) }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>
            </section>

            <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center gap-2 border-t border-line bg-canvas/95 px-1 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur">
                <button type="submit" wire:loading.attr="disabled" wire:target="save" data-action="save"
                        class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-9 sm:text-[13px]">
                    <x-crm.icon name="save" :size="15" /> {{ __('products.drawings.settings.save') }}
                </button>
            </div>
        </form>
    </div>
</div>
