<div x-data="{ view: 'edit' }">
@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
@php($localeNames = config('crm.locale_names'))
@php($locales = config('crm.locales'))
@php($required = \App\Models\OfferTemplate::REQUIRED_TEXTS)
@php($filledCount = fn ($locale) => collect($required)->filter(fn ($field) => trim((string) ($texts[$locale][$field] ?? '')) !== '')->count())
@php($contrast = $this->contrast())
@php($accents = ['#1E3A8A', '#4F46E5', '#0F766E', '#B45309', '#BE123C', '#111827'])
@php($saveCall = $this->sentOffersCount > 0
    ? '$store.confirm.ask({ title: '.\Illuminate\Support\Js::from(__('crm.settings.templates.confirm.save_title')).', body: '.\Illuminate\Support\Js::from(__('crm.settings.templates.confirm.save_body', ['count' => $this->sentOffersCount])).', confirm: '.\Illuminate\Support\Js::from(__('crm.settings.templates.confirm.save_confirm')).', action: () => $wire.save() })'
    : '$wire.save()')
    <div class="sticky top-[calc(var(--spacing-topbar)+env(safe-area-inset-top))] z-20 -mx-4 mb-4 flex flex-wrap items-center gap-2 border-b border-line bg-canvas/95 px-4 py-3 backdrop-blur min-[901px]:-mx-6 min-[901px]:px-6">
        <a href="{{ route('crm.settings.offer-templates') }}" class="inline-flex min-h-11 items-center gap-1 text-[13px] text-ink-soft hover:underline sm:min-h-0">
            <x-crm.icon name="chevron-left" :size="14" /> {{ __('crm.settings.editor.back') }}
        </a>
        <h1 class="min-w-0 flex-1 truncate text-lg font-bold">{{ $name !== '' ? $name : ($templateId ? __('crm.settings.editor.edit_title') : __('crm.settings.editor.new_title')) }}</h1>
        @if ($isDefault)<x-crm.badge tone="info">{{ __('crm.settings.templates.default') }}</x-crm.badge>@endif
        <a href="{{ route('crm.settings.offer-templates') }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('crm.settings.editor.cancel') }}</a>
        <button type="button" x-on:click="{{ $saveCall }}" wire:loading.attr="disabled" data-action="save-template"
                class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">
            <span wire:loading.remove wire:target="save">{{ __('crm.settings.save') }}</span>
            <span wire:loading wire:target="save">{{ __('crm.settings.saving') }}</span>
        </button>
    </div>

    @if ($this->sentOffersCount > 0)
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-used-warning>{{ __('crm.settings.editor.used_warning', ['count' => $this->sentOffersCount]) }}</div>
    @endif
    @if ($errors->any())
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">
            <ul class="list-disc pl-4">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    {{-- Phones: Edit | Preview toggle instead of two columns. --}}
    <div class="mb-3 grid grid-cols-2 gap-1 rounded-[11px] border border-line bg-white p-1 xl:hidden" role="group">
        <button type="button" x-on:click="view = 'edit'" x-bind:aria-pressed="(view === 'edit').toString()" class="min-h-11 rounded-lg text-sm font-semibold aria-pressed:bg-primary-light aria-pressed:text-primary-dark">{{ __('crm.settings.editor.edit_tab') }}</button>
        <button type="button" x-on:click="view = 'preview'" x-bind:aria-pressed="(view === 'preview').toString()" class="min-h-11 rounded-lg text-sm font-semibold aria-pressed:bg-primary-light aria-pressed:text-primary-dark">{{ __('crm.settings.editor.preview') }}</button>
    </div>

    <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div class="flex min-w-0 flex-col gap-4" x-bind:class="view === 'preview' && 'max-xl:hidden'">
            <section class="overflow-hidden rounded-[14px] border border-line bg-white">
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.settings.editor.general') }}</h2></div>
                <div class="flex flex-col gap-4 px-4 py-4 sm:px-4.5">
                    <div>
                        <label for="template-name" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('crm.settings.editor.name') }}</label>
                        <input id="template-name" type="text" wire:model.blur="name" maxlength="120" class="{{ $inputClass }}" aria-describedby="template-name-hint">
                        <p id="template-name-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('crm.settings.editor.name_hint') }}</p>
                    </div>
                    <div class="flex flex-wrap gap-x-6 gap-y-2">
                        <label class="inline-flex min-h-11 items-center gap-2 text-sm sm:min-h-0"><input type="checkbox" wire:model.live="isDefault" class="size-4 accent-primary"> {{ __('crm.settings.editor.is_default') }}</label>
                        <label class="inline-flex min-h-11 items-center gap-2 text-sm sm:min-h-0"><input type="checkbox" wire:model.live="isActive" class="size-4 accent-primary"> {{ __('crm.settings.editor.is_active') }}</label>
                    </div>
                    <div>
                        <span class="mb-1 block text-sm font-semibold sm:text-[12.5px]" id="accent-label">{{ __('crm.settings.editor.accent') }}</span>
                        <div class="flex flex-wrap items-center gap-2" role="group" aria-labelledby="accent-label">
                            @foreach ($accents as $hex)
                                <button type="button" wire:click="$set('accentColor', '{{ $hex }}')" wire:key="accent-{{ $hex }}" aria-pressed="{{ strtoupper($accentColor) === $hex ? 'true' : 'false' }}"
                                        aria-label="{{ __('crm.settings.editor.accent_swatch', ['hex' => $hex]) }}" title="{{ $hex }}"
                                        class="size-11 cursor-pointer rounded-lg border-2 border-white ring-1 ring-line aria-pressed:ring-2 aria-pressed:ring-ink sm:size-9" style="background: {{ $hex }}"></button>
                            @endforeach
                            <label for="accent-hex" class="sr-only">{{ __('crm.settings.editor.accent_hex') }}</label>
                            <input id="accent-hex" type="text" wire:model.live.debounce.400ms="accentColor" maxlength="7" class="{{ $inputClass }} w-28 font-mono uppercase" aria-describedby="accent-contrast">
                        </div>
                        <p id="accent-contrast" @class(['mt-1 text-[12.5px] font-semibold', 'text-ok-fg' => $contrast >= 4.5, 'text-bad-fg' => $contrast < 4.5]) role="status" data-contrast="{{ $contrast }}">
                            {{ $contrast >= 4.5 ? __('crm.settings.editor.contrast_ok', ['ratio' => number_format($contrast, 1)]) : __('crm.settings.editor.contrast_bad', ['ratio' => number_format($contrast, 1)]) }}
                        </p>
                    </div>
                    <div>
                        <label for="template-signatory" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('crm.settings.editor.signatory') }}</label>
                        <input id="template-signatory" type="text" wire:model.live.debounce.500ms="signatoryName" maxlength="120" class="{{ $inputClass }}">
                    </div>
                </div>
            </section>

            <section class="overflow-hidden rounded-[14px] border border-line bg-white">
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.settings.editor.images') }}</h2></div>
                <div class="grid gap-4 px-4 py-4 sm:grid-cols-2 sm:px-4.5">
                    @foreach (['logo' => 'logo', 'signature' => 'signature', 'stamp' => 'stamp', 'previewImage' => 'preview_image'] as $property => $image)
                        @php($storedPath = $this->template?->{$image.'_path'})
                        <div wire:key="image-{{ $image }}">
                            <label for="template-{{ $image }}" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __("crm.settings.editor.{$image}") }}</label>
                            @if ($this->{$property})
                                <img src="{{ $this->{$property}->isPreviewable() ? $this->{$property}->temporaryUrl() : '' }}" alt="" class="mb-2 h-12 w-auto rounded border border-line bg-white p-1">
                            @elseif ($storedPath && ! ($remove[$image] ?? false) && Storage::disk('public')->exists($storedPath))
                                <img src="{{ Storage::disk('public')->url($storedPath) }}" alt="" class="mb-2 h-12 w-auto rounded border border-line bg-white p-1">
                            @endif
                            <input id="template-{{ $image }}" type="file" wire:model="{{ $property }}" accept="image/png,image/jpeg" class="block w-full text-sm" aria-describedby="template-{{ $image }}-hint">
                            <p id="template-{{ $image }}-hint" class="mt-1 text-[12px] text-ink-soft">{{ $image === 'preview_image' ? __('crm.settings.editor.preview_image_hint') : __('crm.settings.editor.image_hint') }}</p>
                            @if ($storedPath)
                                <label class="mt-1 inline-flex min-h-11 items-center gap-2 text-[12.5px] sm:min-h-0"><input type="checkbox" wire:model.live="remove.{{ $image }}" class="accent-primary"> {{ __('crm.settings.editor.remove') }}</label>
                            @endif
                            @error($property) <p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="overflow-hidden rounded-[14px] border border-line bg-white" x-data="{
                         focusNextMissing() { this.$root.querySelector('[data-required-empty]:not([hidden]) textarea, [data-required-empty]:not([hidden]) input')?.focus(); },
                         moveTab(event, direction) {
                             const tabs = [...this.$root.querySelectorAll('[role=tab]')];
                             let index = tabs.indexOf(event.target) + direction;
                             if (direction === 'first') { index = 0; } else if (direction === 'last') { index = tabs.length - 1; }
                             const next = tabs[(index + tabs.length) % tabs.length];
                             next.focus(); next.click();
                         },
                     }">
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.settings.editor.texts') }}</h2></div>
                <div class="px-4 pt-3 sm:px-4.5">
                    <div class="flex gap-1.5" role="tablist" aria-label="{{ __('crm.settings.editor.languages_label') }}">
                        @foreach ($locales as $locale)
                            @php($filled = $filledCount($locale))
                            <button type="button" role="tab" id="tab-{{ $locale }}" aria-controls="panel-texts" aria-selected="{{ $tab === $locale ? 'true' : 'false' }}" tabindex="{{ $tab === $locale ? '0' : '-1' }}"
                                    wire:click="$set('tab', '{{ $locale }}')" wire:key="tab-{{ $locale }}"
                                    x-on:keydown.right.prevent="moveTab($event, 1)" x-on:keydown.left.prevent="moveTab($event, -1)"
                                    x-on:keydown.home.prevent="moveTab($event, 'first')" x-on:keydown.end.prevent="moveTab($event, 'last')"
                                    @class(['inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-t-lg border border-b-0 px-3 text-sm font-semibold sm:min-h-9', 'border-line bg-white' => $tab === $locale, 'border-transparent text-ink-soft hover:bg-muted-bg' => $tab !== $locale])>
                                {{ strtoupper($locale) }}
                                <span @class(['rounded-full px-1.5 text-[11px] font-bold', 'bg-ok-bg text-ok-fg' => $filled === 3, 'bg-warn-bg text-warn-fg' => $filled > 0 && $filled < 3, 'bg-muted-bg text-muted-fg' => $filled === 0]) data-tab-count="{{ $locale }}">{{ $filled === 3 ? '✓' : $filled.'/3' }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
                <div id="panel-texts" role="tabpanel" aria-labelledby="tab-{{ $tab }}" class="flex flex-col gap-4 border-t border-line px-4 py-4 sm:px-4.5">
                    @php($filled = $filledCount($tab))
                    <div @class(['flex flex-wrap items-center justify-between gap-2 rounded-lg px-3 py-2 text-[12.5px]', 'bg-ok-bg text-ok-fg' => $filled === 3, 'bg-warn-bg text-warn-fg' => $filled < 3]) role="status">
                        <span>{{ $filled === 3 ? __('crm.settings.editor.summary_complete', ['language' => $localeNames[$tab]]) : __('crm.settings.editor.summary_incomplete', ['language' => $localeNames[$tab], 'filled' => $filled]) }}</span>
                        @if ($filled < 3)
                            <button type="button" x-on:click="focusNextMissing()" class="min-h-11 cursor-pointer font-semibold underline sm:min-h-0">{{ __('crm.settings.editor.next_missing') }}</button>
                        @endif
                    </div>
                    @foreach (\App\Models\OfferTemplate::TEXT_FIELDS as $field)
                        @php($isRequired = in_array($field, $required, true))
                        @php($isEmpty = trim((string) ($texts[$tab][$field] ?? '')) === '')
                        <div wire:key="text-{{ $tab }}-{{ $field }}" @if ($isRequired && $isEmpty) data-required-empty @endif>
                            <div class="mb-1 flex flex-wrap items-center gap-2">
                                <label for="text-{{ $tab }}-{{ $field }}" class="text-sm font-semibold sm:text-[12.5px]">{{ __("crm.settings.editor.fields.{$field}") }}</label>
                                @if ($isRequired)
                                    <span @class(['rounded-full px-2 py-px text-[11px] font-bold', 'bg-bad-bg text-bad-fg' => $isEmpty, 'bg-info-bg text-info-fg' => ! $isEmpty])>{{ $isEmpty ? __('crm.settings.editor.empty_required') : __('crm.settings.editor.required') }}</span>
                                @else
                                    <span class="rounded-full bg-muted-bg px-2 py-px text-[11px] font-bold text-muted-fg">{{ __('crm.settings.editor.optional') }}</span>
                                @endif
                            </div>
                            @if (in_array($field, ['title', 'position'], true))
                                <input id="text-{{ $tab }}-{{ $field }}" type="text" lang="{{ $tab }}" wire:model.live.debounce.500ms="texts.{{ $tab }}.{{ $field }}" maxlength="120" class="{{ $inputClass }}">
                            @else
                                <textarea id="text-{{ $tab }}-{{ $field }}" lang="{{ $tab }}" rows="{{ $field === 'intro' ? 3 : 2 }}" wire:model.live.debounce.500ms="texts.{{ $tab }}.{{ $field }}" maxlength="2000"
                                          class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base outline-none focus:border-primary sm:text-[13px]"></textarea>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="overflow-hidden rounded-[14px] border border-line bg-white">
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.settings.editor.columns') }}</h2></div>
                <div class="grid gap-2 px-4 py-4 sm:grid-cols-2 sm:px-4.5">
                    @foreach (array_keys(\App\Models\OfferTemplate::COLUMNS) as $column)
                        <label class="inline-flex min-h-11 items-center gap-2 text-sm sm:min-h-0" wire:key="column-{{ $column }}">
                            <input type="checkbox" wire:model.live="columns.{{ $column }}" class="size-4 accent-primary"> {{ __("crm.settings.editor.column.{$column}") }}
                        </label>
                    @endforeach
                </div>
                <div class="grid gap-4 border-t border-line px-4 py-4 sm:grid-cols-2 sm:px-4.5">
                    @foreach (['priceVat' => 'price_vat', 'amountVat' => 'amount_vat'] as $property => $setting)
                        <div wire:key="vat-display-{{ $setting }}">
                            <label for="template-{{ $setting }}" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __("crm.settings.editor.{$setting}") }}</label>
                            <select id="template-{{ $setting }}" wire:model.live="{{ $property }}" data-vat-display="{{ $setting }}" aria-describedby="vat-display-hint"
                                    @error($property) aria-invalid="true" @enderror class="{{ $inputClass }}">
                                @foreach (\App\Enums\VatDisplay::cases() as $mode)
                                    <option value="{{ $mode->value }}">{{ $mode->label() }}</option>
                                @endforeach
                            </select>
                            @error($property) <p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                        </div>
                    @endforeach
                    <p id="vat-display-hint" class="text-[12px] text-ink-soft sm:col-span-2">{{ __('crm.settings.editor.vat_display_hint') }}</p>
                </div>
            </section>
        </div>

        <div class="min-w-0" x-bind:class="view === 'edit' && 'max-xl:hidden'">
            <div class="sticky top-[calc(var(--spacing-topbar)+5rem)] overflow-hidden rounded-[14px] border border-line bg-slate-200 p-3">
                <div class="mb-2 text-[12.5px] font-semibold text-ink-soft">{{ __('crm.settings.editor.preview') }} · {{ __('crm.settings.editor.preview_hint', ['language' => $localeNames[$tab]]) }}</div>
                <div class="overflow-x-auto">
                    @include('offer-document.styles')
                    <div class="mx-auto w-full max-w-[794px] bg-white p-6 shadow sm:p-10" data-template-preview>{!! $this->previewHtml !!}</div>
                </div>
            </div>
        </div>
    </div>
</div>
