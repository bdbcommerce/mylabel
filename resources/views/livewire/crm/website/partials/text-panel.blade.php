{{--
    One language tab of the post / page editor (S6): "Start from the Uzbek text" (ru/en), title, summary (posts), the
    text (x-crm.rich-text), SEO title and description with counters (warn above 60 / 160). All tabs are rendered and
    shown by the Alpine `tab`, so switching keeps every editor alive.
--}}
@php
    $inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 disabled:bg-muted-bg sm:min-h-9 sm:text-[13px]';
    $areaClass = 'w-full rounded-lg border border-line bg-white px-3 py-2 text-base outline-none focus:border-primary aria-invalid:border-red-500 disabled:bg-muted-bg sm:text-[13px]';
    $labelClass = 'mb-1 block text-sm font-semibold sm:text-[13px]';
    $errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg';
    $language = config("crm.locale_names.{$locale}");
    $isDefault = $locale === config('crm.default_locale');
    $state = $this->languageState($locale);
    $field = fn (string $name) => "texts.{$locale}.{$name}";
    $id = fn (string $name) => $idPrefix.'-texts-'.$locale.'-'.$name;
    $counter = function (string $name, int $max, ?int $warnAbove = null) use ($texts, $locale) {
        $length = mb_strlen($texts[$locale][$name] ?? '');
        $over = $warnAbove !== null && $length > $warnAbove;

        return '<span class="font-normal '.($over ? 'text-warn-fg' : 'text-ink-soft').'">('.$length.' / '.($warnAbove ?? $max).')</span>';
    };
@endphp
<div id="{{ $idPrefix }}-panel-{{ $locale }}" role="tabpanel" aria-labelledby="{{ $idPrefix }}-tab-{{ $locale }}" x-show="tab === '{{ $locale }}'" @unless ($isDefault) x-cloak @endunless
     class="flex flex-col gap-4 border-t border-line px-4 py-4 sm:px-4.5" wire:key="{{ $idPrefix }}-panel-{{ $locale }}" data-panel="{{ $locale }}">
    @if (! $isDefault && $canManage)
        @php($hasText = $state !== 'empty')
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-[11px] bg-canvas px-3 py-2 text-[13px]">
            <span class="text-ink-soft">{{ $state === 'complete' ? __('cms.editor.language_complete', ['language' => $language]) : __('cms.editor.language_hidden', ['language' => $language]) }}</span>
            <button type="button" data-action="copy-from-uz-{{ $locale }}"
                    @if ($hasText)
                        x-on:click="$store.confirm.ask({ title: @js(__('cms.editor.copy.title', ['language' => $language])), body: @js(__('cms.editor.copy.body')), confirm: @js(__('cms.editor.copy.button')), tone: 'danger', action: () => $wire.copyFromDefault('{{ $locale }}') })"
                    @else
                        wire:click="copyFromDefault('{{ $locale }}')"
                    @endif
                    class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-8">{{ __('cms.editor.copy.button') }}</button>
        </div>
    @endif

    <div>
        <label for="{{ $id('title') }}" class="{{ $labelClass }}">{{ __('cms.editor.fields.title') }}@if ($isDefault)<span class="text-bad-fg" aria-hidden="true">*</span>@endif {!! $counter('title', 160) !!}</label>
        <input id="{{ $id('title') }}" type="text" lang="{{ $locale }}" maxlength="160" wire:model.live.blur="{{ $field('title') }}" @disabled(! $canManage)
               @error($field('title')) aria-invalid="true" aria-describedby="{{ $id('title') }}-error" @enderror
               class="{{ $inputClass }} text-[17px] font-semibold sm:text-[15px]">
        @error($field('title'))<p id="{{ $id('title') }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
    </div>

    @if ($withSummary)
        <div>
            <label for="{{ $id('summary') }}" class="{{ $labelClass }}">{{ __('cms.editor.fields.summary') }} {!! $counter('summary', 240) !!}</label>
            <textarea id="{{ $id('summary') }}" rows="2" lang="{{ $locale }}" maxlength="240" wire:model.blur="{{ $field('summary') }}" @disabled(! $canManage)
                      aria-describedby="{{ $id('summary') }}-hint" @error($field('summary')) aria-invalid="true" @enderror class="{{ $areaClass }}"></textarea>
            <p id="{{ $id('summary') }}-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('cms.editor.summary_hint') }}</p>
            @error($field('summary'))<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>
    @endif

    <div>
        <span class="{{ $labelClass }}" id="{{ $id('body') }}-label">{{ __('cms.editor.fields.body') }}@if ($isDefault)<span class="text-bad-fg" aria-hidden="true">*</span>@endif</span>
        <x-crm.rich-text :id="$id('body')" :model="$field('body')" :locale="$locale" :label="__('cms.editor.fields.body').' ('.$language.')'"
                         :content="$texts[$locale]['body'] ?? ''" :editable="$canManage" :images="$imagesEnabled" :images-hint="$imagesHint"
                         :invalid="$errors->has($field('body'))" :describedby="$errors->has($field('body')) ? $id('body').'-error' : null" />
        @error($field('body'))<p id="{{ $id('body') }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
    </div>

    <div class="grid gap-4 border-t border-dashed border-line pt-4">
        <div>
            <label for="{{ $id('seo_title') }}" class="{{ $labelClass }}">{{ __('cms.editor.fields.seo_title') }} {!! $counter('seo_title', 70, 60) !!}</label>
            <input id="{{ $id('seo_title') }}" type="text" lang="{{ $locale }}" maxlength="70" wire:model.live.debounce.500ms="{{ $field('seo_title') }}" @disabled(! $canManage)
                   placeholder="{{ $texts[$locale]['title'] ?? '' }}" aria-describedby="{{ $id('seo_title') }}-hint" @error($field('seo_title')) aria-invalid="true" @enderror class="{{ $inputClass }}">
            <p id="{{ $id('seo_title') }}-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('cms.editor.seo_title_hint') }}</p>
            @error($field('seo_title'))<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="{{ $id('seo_description') }}" class="{{ $labelClass }}">{{ __('cms.editor.fields.seo_description') }} {!! $counter('seo_description', 300, 160) !!}</label>
            <textarea id="{{ $id('seo_description') }}" rows="2" lang="{{ $locale }}" maxlength="300" wire:model.live.debounce.500ms="{{ $field('seo_description') }}" @disabled(! $canManage)
                      @error($field('seo_description')) aria-invalid="true" @enderror class="{{ $areaClass }}"></textarea>
            @error($field('seo_description'))<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>
    </div>
</div>
