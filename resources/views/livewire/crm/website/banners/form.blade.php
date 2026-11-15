{{--
    Slide form (S6): texts per language (tabs with Complete / Incomplete / Empty marks), one link, desktop + phone
    images, Showing (toggle, From / To); a sticky preview in the current shop theme on the right (phones: Form | Preview
    switch). The max-5 rule is checked on Save (BannerSlider, under a lock). Delete through x-crm.confirm-modal.
    Without website.manage: read-only values, no Save / Delete / uploads.
--}}
@php
    $inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 disabled:bg-muted-bg sm:min-h-9 sm:text-[13px]';
    $labelClass = 'mb-1 block text-sm font-semibold sm:text-[13px]';
    $hintClass = 'mt-1 text-[12.5px] text-ink-soft';
    $errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg';
    $cardClass = 'overflow-hidden rounded-[14px] border border-line bg-white';
    $cardHead = 'border-b border-line px-4 py-3.5 sm:px-4.5';
    $cardBody = 'flex flex-col gap-4 px-4 py-4 sm:px-4.5';
    $locales = config('crm.locales');
    $localeNames = config('crm.locale_names');
    $errorTabs = $this->errorTabs();
    $t = $tokens = config("shop.theme_previews.{$theme}") ?? config('shop.theme_previews.mylabel');
    $title = $banner?->titleFor('uz') ?: __('cms.banners.new_title');
    $deleteCall = $banner ? '$store.confirm.ask({ title: '.\Illuminate\Support\Js::from(__('cms.banners.delete.title', ['title' => $banner->titleFor('uz')])).', body: '.\Illuminate\Support\Js::from(__('cms.banners.delete.body')).', confirm: '.\Illuminate\Support\Js::from(__('cms.banners.delete.button')).', busy: '.\Illuminate\Support\Js::from(__('cms.banners.delete.busy')).', tone: \'danger\', action: () => { window.crmLeaving = true; return $wire.delete(); } })' : '';
@endphp
<div data-guard-scope x-data="{ tab: 'uz', view: 'form', device: 'desktop', uploading: false }" x-on:crm-uploading="uploading = $event.detail.busy"
     @if ($canManage) x-on:keydown.ctrl.s.window.prevent="if (! uploading) $wire.save()" x-on:keydown.meta.s.window.prevent="if (! uploading) $wire.save()" @endif>
    @if ($canManage)
        <x-crm.unsaved-guard :dirty="$dirty" track-input :title="__('cms.leave.title')" :body="__('cms.leave.body')" :confirm="__('cms.leave.discard')" :cancel="__('cms.leave.keep')" />
    @endif

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.website') }}</span>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.website.banners') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.website-banners') }}</a>
    </nav>
    <h1 class="text-[22px] font-bold break-words">{{ $title }}</h1>
    @unless ($canManage)
        <p class="mt-1 text-[13px] text-ink-soft" data-view-only>{{ __('cms.view_only') }}</p>
    @endunless

    <p class="sr-only" role="status" data-saved-live>{{ $saved }}</p>
    @if ($saved)
        <div class="mt-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-saved>{{ $saved }}</div>
    @endif

    @if ($errors->any())
        <div class="mt-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-error-summary>
            <p class="font-semibold">{{ __('cms.fix_errors') }}</p>
            <ul class="mt-1 list-disc pl-5">
                @foreach ($errors->getMessages() as $key => $messages)
                    @php($fieldId = 'banner-'.str_replace('.', '-', $key))
                    <li wire:key="summary-{{ $key }}">
                        <a href="#{{ $fieldId }}" class="underline"
                           x-on:click.prevent="@if (isset($errorTabs[$key])) tab = '{{ $errorTabs[$key] }}'; @endif view = 'form'; $nextTick(() => document.getElementById('{{ $fieldId }}')?.focus())">{{ $messages[0] }}</a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Phones: Form | Preview. --}}
    <div class="mt-4 grid grid-cols-2 gap-1 rounded-[11px] border border-line bg-white p-1 xl:hidden" role="tablist" aria-label="{{ __('cms.banners.form.view_switch') }}">
        <button type="button" role="tab" x-on:click="view = 'form'" x-bind:aria-selected="(view === 'form').toString()" class="min-h-11 rounded-lg text-sm font-semibold aria-selected:bg-primary-light aria-selected:text-primary-dark">{{ __('cms.banners.form.form_tab') }}</button>
        <button type="button" role="tab" x-on:click="view = 'preview'" x-bind:aria-selected="(view === 'preview').toString()" class="min-h-11 rounded-lg text-sm font-semibold aria-selected:bg-primary-light aria-selected:text-primary-dark">{{ __('cms.banners.form.preview_tab') }}</button>
    </div>

    <form wire:submit="save" novalidate class="mt-4 grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div class="flex min-w-0 flex-col gap-4" x-bind:class="view === 'preview' && 'max-xl:hidden'">
            {{-- Text --}}
            <section class="{{ $cardClass }}" aria-labelledby="banner-text-title">
                <div class="{{ $cardHead }}">
                    <h2 id="banner-text-title" class="text-[15px] font-bold">{{ __('cms.banners.form.text') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('cms.banners.form.text_hint') }}</p>
                </div>
                @include('livewire.crm.website.partials.language-tabs', ['idPrefix' => 'banner', 'states' => collect($locales)->mapWithKeys(fn ($locale) => [$locale => $this->languageState($locale)])->all(), 'errorTabs' => $errorTabs])
                @foreach ($locales as $locale)
                    <div id="banner-panel-{{ $locale }}" role="tabpanel" aria-labelledby="banner-tab-{{ $locale }}" x-show="tab === '{{ $locale }}'" @if ($locale !== 'uz') x-cloak @endif
                         class="{{ $cardBody }}" wire:key="banner-panel-{{ $locale }}">
                        @foreach (['title' => \App\Models\Banner::TITLE_MAX, 'text' => \App\Models\Banner::TEXT_MAX, 'button' => \App\Models\Banner::BUTTON_MAX] as $field => $max)
                            @php($key = "texts.{$locale}.{$field}")
                            @php($fieldId = 'banner-'.str_replace('.', '-', $key))
                            <div>
                                <label for="{{ $fieldId }}" class="{{ $labelClass }}">
                                    {{ __("cms.banners.fields.{$field}") }}@if ($field === 'title' && $locale === 'uz')<span class="text-bad-fg" aria-hidden="true">*</span>@endif
                                    <span class="font-normal text-ink-soft">({{ mb_strlen($texts[$locale][$field]) }} / {{ $max }})</span>
                                </label>
                                @if ($field === 'text')
                                    <textarea id="{{ $fieldId }}" rows="2" lang="{{ $locale }}" maxlength="{{ $max }}" wire:model.live.debounce.400ms="{{ $key }}" @disabled(! $canManage)
                                              @error($key) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @enderror
                                              class="w-full rounded-lg border border-line bg-white px-3 py-2 text-base outline-none focus:border-primary aria-invalid:border-red-500 disabled:bg-muted-bg sm:text-[13px]"></textarea>
                                @else
                                    <input id="{{ $fieldId }}" type="text" lang="{{ $locale }}" maxlength="{{ $max }}" wire:model.live.debounce.400ms="{{ $key }}" @disabled(! $canManage)
                                           @error($key) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @else @if ($field === 'button') aria-describedby="{{ $fieldId }}-hint" @endif @enderror
                                           class="{{ $inputClass }}">
                                @endif
                                @if ($field === 'button')
                                    <p id="{{ $fieldId }}-hint" class="{{ $hintClass }}">{{ __('cms.banners.form.button_hint') }}</p>
                                @endif
                                @error($key)<p id="{{ $fieldId }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                            </div>
                        @endforeach
                    </div>
                @endforeach
                <div class="border-t border-dashed border-line px-4 py-4 sm:px-4.5">
                    <label for="banner-link" class="{{ $labelClass }}">{{ __('cms.banners.fields.link') }} <span class="font-normal text-ink-soft">({{ __('cms.banners.form.all_languages') }})</span></label>
                    <input id="banner-link" type="text" inputmode="url" maxlength="500" wire:model.live.debounce.400ms="link" @disabled(! $canManage) autocapitalize="off" spellcheck="false"
                           placeholder="/catalog/ribbons" aria-describedby="banner-link-hint @error('link') banner-link-error @enderror" @error('link') aria-invalid="true" @enderror
                           class="{{ $inputClass }} font-mono">
                    <p id="banner-link-hint" class="{{ $hintClass }}">{{ __('cms.banners.form.link_hint') }}</p>
                    @error('link')<p id="banner-link-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                </div>
            </section>

            {{-- Images --}}
            <section class="{{ $cardClass }}" aria-labelledby="banner-images-title">
                <div class="{{ $cardHead }}">
                    <h2 id="banner-images-title" class="text-[15px] font-bold">{{ __('cms.banners.form.images') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('cms.banners.form.images_hint') }}</p>
                </div>
                <div class="{{ $cardBody }}">
                    <x-crm.image-upload model="desktop" id="banner-desktop" :label="__('cms.banners.fields.desktop')" :url="$desktopUrl" ratio="3/1" required
                                        :hint="__('cms.banners.form.desktop_hint')" :editable="$canManage"
                                        :warning="$desktopSmall ? __('cms.banners.form.too_small', ['size' => '1440 × 480']) : null" />
                    <x-crm.image-upload model="phone" id="banner-phone" :label="__('cms.banners.fields.phone')" :url="$phoneUrl" ratio="4/3"
                                        :hint="__('cms.banners.form.phone_hint')" :editable="$canManage" remove-model="removePhone" :can-remove="(bool) $banner?->phone_image"
                                        :warning="$phoneSmall ? __('cms.banners.form.too_small', ['size' => '900 × 675']) : ($phoneUrl ? null : __('cms.banners.form.no_phone_warning'))" />
                </div>
            </section>

            {{-- Showing --}}
            <section class="{{ $cardClass }}" aria-labelledby="banner-showing-title">
                <div class="{{ $cardHead }}">
                    <h2 id="banner-showing-title" class="text-[15px] font-bold">{{ __('cms.banners.form.showing') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('cms.banners.form.showing_hint') }}</p>
                </div>
                <div class="{{ $cardBody }}">
                    <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-line px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                        <input id="banner-isEnabled" type="checkbox" wire:model.live="isEnabled" @disabled(! $canManage) class="mt-0.5 size-4 accent-primary" data-field="is-enabled"
                               @error('isEnabled') aria-invalid="true" aria-describedby="banner-isEnabled-error" @enderror>
                        <span>
                            <span class="block text-sm font-semibold sm:text-[13px]">{{ __('cms.banners.fields.is_enabled') }}</span>
                            <span class="block text-[12.5px] text-ink-soft">{{ __('cms.banners.form.enabled_hint') }}</span>
                        </span>
                    </label>
                    @error('isEnabled')
                        <div id="banner-isEnabled-error" class="rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg" data-limit-error>
                            <p>{{ $message }}</p>
                            <ul class="mt-1 list-disc pl-5">
                                @foreach ($limitBlockers as $blocker)
                                    <li wire:key="blocker-{{ $blocker['id'] }}"><a href="{{ route('crm.website.banners.edit', $blocker['id']) }}" class="font-semibold underline">{{ $blocker['title'] }}</a></li>
                                @endforeach
                            </ul>
                            <p class="mt-1">{{ __('cms.banners.errors.full_hint') }}</p>
                        </div>
                    @else
                        <p class="text-[12.5px] text-ink-soft" data-places="{{ $placesUsed }}">{{ __('cms.banners.form.places', ['used' => $placesUsed, 'max' => $maxPlaces]) }}</p>
                    @enderror
                    @if ($startedOffBecauseFull)
                        <p class="rounded-[11px] bg-info-bg px-3 py-2 text-[13px] text-info-fg" data-started-off>{{ __('cms.banners.form.started_off', ['max' => $maxPlaces]) }}</p>
                    @endif
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="banner-startsOn" class="{{ $labelClass }}">{{ __('cms.banners.fields.from') }}</label>
                            <input id="banner-startsOn" type="date" wire:model.live="startsOn" @disabled(! $canManage) @error('startsOn') aria-invalid="true" aria-describedby="banner-startsOn-error" @enderror class="{{ $inputClass }}">
                            @error('startsOn')<p id="banner-startsOn-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="banner-endsOn" class="{{ $labelClass }}">{{ __('cms.banners.fields.to') }}</label>
                            <input id="banner-endsOn" type="date" wire:model.live="endsOn" @disabled(! $canManage) @error('endsOn') aria-invalid="true" aria-describedby="banner-endsOn-error" @enderror class="{{ $inputClass }}">
                            @error('endsOn')<p id="banner-endsOn-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    @if ($endedAlready)
                        <p class="rounded-[11px] bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" data-ended-warning>{{ __('cms.banners.form.ended_warning') }}</p>
                    @endif
                </div>
            </section>

            @if ($banner && $canManage)
                <section class="{{ $cardClass }} sm:hidden" aria-labelledby="banner-delete-title">
                    <div class="{{ $cardBody }}">
                        <h2 id="banner-delete-title" class="text-[15px] font-bold">{{ __('cms.banners.delete.card_title') }}</h2>
                        <p class="text-[13px] text-ink-soft">{{ __('cms.banners.delete.card_hint') }}</p>
                        <button type="button" x-on:click="{{ $deleteCall }}" data-action="delete-slide"
                                class="inline-flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-red-200 bg-white px-3 text-[15px] font-semibold text-bad-fg hover:bg-bad-bg">
                            <x-crm.icon name="trash" :size="15" /> {{ __('cms.banners.delete.button') }}…
                        </button>
                    </div>
                </section>
            @endif
        </div>

        {{-- Preview --}}
        <div class="min-w-0" x-bind:class="view === 'form' && 'max-xl:hidden'">
            <div class="sticky top-[calc(var(--spacing-topbar)+1rem)] overflow-hidden rounded-[14px] border border-line bg-white" data-preview>
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                    <span class="text-[13px] text-ink-soft"><b class="text-ink">{{ __('cms.banners.form.preview') }}</b> · {{ __('cms.banners.form.preview_theme', ['theme' => __("cms.appearance.themes.{$theme}.name")]) }}</span>
                    <div class="flex gap-1" role="group" aria-label="{{ __('cms.banners.form.device') }}">
                        <button type="button" x-on:click="device = 'desktop'" x-bind:aria-pressed="(device === 'desktop').toString()" class="flex min-h-11 cursor-pointer items-center gap-1 rounded-lg px-2.5 text-[13px] font-semibold aria-pressed:bg-primary-light aria-pressed:text-primary-dark sm:min-h-9">
                            <x-crm.icon name="desktop" :size="15" /> {{ __('cms.banners.form.desktop') }}
                        </button>
                        <button type="button" x-on:click="device = 'phone'" x-bind:aria-pressed="(device === 'phone').toString()" class="flex min-h-11 cursor-pointer items-center gap-1 rounded-lg px-2.5 text-[13px] font-semibold aria-pressed:bg-primary-light aria-pressed:text-primary-dark sm:min-h-9">
                            <x-crm.icon name="phone" :size="15" /> {{ __('cms.banners.form.phone') }}
                        </button>
                    </div>
                </div>
                <div class="p-4" style="background: {{ $t['bg'] }}" aria-hidden="true">
                    @foreach ($locales as $locale)
                        @php($previewTitle = trim($texts[$locale]['title']))
                        <div x-show="tab === '{{ $locale }}'" @if ($locale !== 'uz') x-cloak @endif wire:key="preview-{{ $locale }}" lang="{{ $locale }}">
                            @if ($previewTitle === '')
                                <p class="rounded-lg border border-dashed border-line bg-white px-4 py-8 text-center text-[13px] text-ink-soft" data-preview-hidden="{{ $locale }}">{{ __('cms.banners.form.preview_hidden', ['language' => __("cms.languages_genitive.{$locale}")]) }}</p>
                            @else
                                @php($panel = '<div style="background:'.$t['dark'].';color:'.$t['on_dark'].'" class="flex flex-col justify-center gap-2 p-4">'
                                    .'<p class="text-[15px] leading-snug font-bold">'.e($previewTitle).'</p>'
                                    .(trim($texts[$locale]['text']) !== '' ? '<p class="text-[12px] leading-snug" style="color:'.$t['on_dark_2'].'">'.e(trim($texts[$locale]['text'])).'</p>' : '')
                                    .(trim($link) !== '' && trim($texts[$locale]['button']) !== '' ? '<span class="mt-1 inline-flex w-fit rounded-md px-3 py-1.5 text-[12px] font-bold" style="background:'.$t['accent'].';color:'.$t['on_accent'].'">'.e(trim($texts[$locale]['button'])).'</span>' : '')
                                    .'</div>')
                                <div x-show="device === 'desktop'" class="grid overflow-hidden rounded-lg" style="grid-template-columns: 45% 55%; aspect-ratio: 3/1">
                                    {!! $panel !!}
                                    <div class="bg-cover bg-center" style="background-color: {{ $t['ph'] }}; @if ($desktopUrl) background-image: url('{{ $desktopUrl }}') @endif"></div>
                                </div>
                                <div x-show="device === 'phone'" x-cloak class="mx-auto max-w-[260px] overflow-hidden rounded-lg">
                                    <div class="bg-cover bg-center" style="aspect-ratio: 4/3; background-color: {{ $t['ph'] }}; @if ($phoneUrl ?? $desktopUrl) background-image: url('{{ $phoneUrl ?? $desktopUrl }}') @endif"></div>
                                    {!! $panel !!}
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Commands --}}
        @if ($canManage)
            <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center gap-2 border-t border-line bg-canvas/95 px-1 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur xl:col-span-2">
                <p class="w-full text-[12.5px] sm:order-last sm:w-auto" role="status">
                    @if ($dirty)
                        <span class="font-semibold text-warn-fg" data-dirty>{{ __('cms.unsaved') }}</span>
                    @elseif ($saved)
                        <span class="text-ok-fg">{{ __('cms.saved_at', ['time' => now()->format('H:i')]) }}</span>
                    @endif
                    <span x-show="uploading" x-cloak class="text-ink-soft">{{ __('cms.upload.wait') }}</span>
                </p>
                <button type="submit" wire:loading.attr="disabled" wire:target="save" x-bind:disabled="uploading" data-action="save"
                        class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9 sm:text-[13px]">
                    <x-crm.icon name="save" :size="15" /> {{ $banner ? __('cms.save') : __('cms.banners.form.create') }}
                </button>
                <a href="{{ route('crm.website.banners') }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('cms.cancel') }}</a>
                @if ($banner)
                    <button type="button" x-on:click="{{ $deleteCall }}" data-action="delete-slide"
                            class="ml-auto hidden min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] border border-red-200 bg-white px-3 text-[15px] font-semibold text-bad-fg hover:bg-bad-bg sm:inline-flex sm:min-h-9 sm:text-[13px]">
                        <x-crm.icon name="trash" :size="15" /> {{ __('cms.banners.delete.button') }}…
                    </button>
                @endif
            </div>
        @endif
    </form>
</div>
