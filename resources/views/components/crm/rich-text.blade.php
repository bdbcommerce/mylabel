{{--
    Rich-text field (S6, posts and pages): Tiptap + toolbar + link and image dialogs (window.crmRichText in app.js;
    Tiptap is a separate chunk loaded only here). Toolbar: role=toolbar with a roving tabindex (←/→), Style select
    (Paragraph / Heading 2 / Heading 3), Bold, Italic | Bulleted, Numbered, Quote | Link, Image | Undo, Redo; toggles carry
    aria-pressed; every button has a label and a tooltip (also on keyboard focus) with its shortcut. Esc then Tab
    leaves the editor. The footer shows words and reading time. Read-only (no website.manage): the sanitized HTML.

    model: the Livewire property ("texts.ru.body"); content: its current HTML; images: false → the Image button is
    disabled with imagesHint (a new post must be saved first).
--}}
@props(['model', 'locale', 'label', 'content' => '', 'editable' => true, 'images' => true, 'imagesHint' => null, 'invalid' => false, 'describedby' => null, 'id'])

@php
    $toolButton = 'group relative flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg aria-pressed:bg-primary-light aria-pressed:text-primary-dark disabled:cursor-default disabled:opacity-40 sm:size-9';
    $tip = 'pointer-events-none absolute top-full left-1/2 z-20 mt-1 hidden -translate-x-1/2 rounded-md bg-ink px-2 py-1 text-[11.5px] font-medium whitespace-nowrap text-white group-hover:block group-focus-visible:block';
    $dialogInput = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:text-[13px]';
    $buttons = [
        ['bold', 'bold', __('cms.editor.toolbar.bold'), 'Ctrl+B', 'bold'],
        ['italic', 'italic', __('cms.editor.toolbar.italic'), 'Ctrl+I', 'italic'],
        '|',
        ['bulletList', 'list', __('cms.editor.toolbar.bullet_list'), 'Ctrl+Shift+8', 'bulletList'],
        ['orderedList', 'list-ordered', __('cms.editor.toolbar.ordered_list'), 'Ctrl+Shift+7', 'orderedList'],
        ['blockquote', 'quote', __('cms.editor.toolbar.quote'), 'Ctrl+Shift+B', 'blockquote'],
    ];
@endphp

@if (! $editable)
    <div id="{{ $id }}" lang="{{ $locale }}" class="crm-prose rounded-[11px] border border-line bg-canvas px-3.5 py-3" data-rich-text-readonly>
        @if (\App\Services\Website\RichText::hasContent($content))
            {!! app(\App\Services\Website\RichText::class)->sanitize($content) !!}
        @else
            <p class="text-ink-soft">{{ __('cms.editor.no_text') }}</p>
        @endif
    </div>
@else
    <div wire:ignore data-rich-text="{{ $model }}"
         x-data="crmRichText({
             model: @js($model),
             locale: @js($locale),
             label: @js($label),
             content: @js($content),
             editable: true,
             imagesEnabled: @js($images),
             messages: {
                 linkInvalid: @js(__('cms.editor.link_invalid')),
                 imageMissing: @js(__('cms.editor.image_missing')),
                 altMissing: @js(__('cms.editor.alt_missing')),
                 imageFailed: @js(__('cms.editor.image_failed')),
             },
         })"
         @class(['overflow-hidden rounded-[11px] border bg-white focus-within:border-primary', 'border-red-500' => $invalid, 'border-line' => ! $invalid])>
        <div x-ref="toolbar" role="toolbar" aria-label="{{ __('cms.editor.toolbar.label', ['field' => $label]) }}" aria-controls="{{ $id }}"
             x-on:keydown="toolbarKey($event)"
             class="flex flex-wrap items-center gap-0.5 border-b border-line bg-canvas px-1.5 py-1">
            <label for="{{ $id }}-style" class="sr-only">{{ __('cms.editor.toolbar.style') }}</label>
            <select id="{{ $id }}-style" data-tb tabindex="0" x-bind:value="style" x-on:change="setStyle($event.target.value)"
                    title="{{ __('cms.editor.toolbar.style') }} (Ctrl+Alt+0 / 2 / 3)"
                    class="min-h-11 w-full cursor-pointer rounded-lg border border-line bg-white px-2 text-base outline-none focus:border-primary sm:min-h-9 sm:w-auto sm:text-[13px]">
                <option value="paragraph">{{ __('cms.editor.toolbar.paragraph') }}</option>
                <option value="h2">{{ __('cms.editor.toolbar.heading2') }}</option>
                <option value="h3">{{ __('cms.editor.toolbar.heading3') }}</option>
            </select>

            @foreach ($buttons as $button)
                @if ($button === '|')
                    <span class="mx-1 h-6 w-px bg-line" aria-hidden="true"></span>
                @else
                    @php([$command, $icon, $name, $shortcut, $state] = $button)
                    <button type="button" data-tb tabindex="-1" x-on:click="run('{{ $command }}')" x-bind:aria-pressed="active.{{ $state }}.toString()"
                            aria-label="{{ $name }}" aria-keyshortcuts="{{ str_replace('Ctrl', 'Control', $shortcut) }}" data-command="{{ $command }}" class="{{ $toolButton }}">
                        <x-crm.icon :name="$icon" :size="17" />
                        <span class="{{ $tip }}" aria-hidden="true">{{ $name }} · {{ $shortcut }}</span>
                    </button>
                @endif
            @endforeach

            <span class="mx-1 h-6 w-px bg-line" aria-hidden="true"></span>
            <button type="button" data-tb tabindex="-1" x-on:click="openLink()" x-bind:aria-pressed="active.link.toString()"
                    aria-label="{{ __('cms.editor.toolbar.link') }}" aria-keyshortcuts="Control+K" data-command="link" class="{{ $toolButton }}">
                <x-crm.icon name="link" :size="17" />
                <span class="{{ $tip }}" aria-hidden="true">{{ __('cms.editor.toolbar.link') }} · Ctrl+K</span>
            </button>
            <button type="button" data-tb tabindex="-1" x-on:click="openImage()" @disabled(! $images)
                    aria-label="{{ __('cms.editor.toolbar.image') }}" @if (! $images) aria-describedby="{{ $id }}-images-hint" @endif data-command="image" class="{{ $toolButton }}">
                <x-crm.icon name="image" :size="17" />
                <span class="{{ $tip }}" aria-hidden="true">{{ __('cms.editor.toolbar.image') }}</span>
            </button>

            <span class="mx-1 h-6 w-px bg-line" aria-hidden="true"></span>
            <button type="button" data-tb tabindex="-1" x-on:click="run('undo')" x-bind:disabled="! canUndo"
                    aria-label="{{ __('cms.editor.toolbar.undo') }}" aria-keyshortcuts="Control+Z" data-command="undo" class="{{ $toolButton }}">
                <x-crm.icon name="undo" :size="17" />
                <span class="{{ $tip }}" aria-hidden="true">{{ __('cms.editor.toolbar.undo') }} · Ctrl+Z</span>
            </button>
            <button type="button" data-tb tabindex="-1" x-on:click="run('redo')" x-bind:disabled="! canRedo"
                    aria-label="{{ __('cms.editor.toolbar.redo') }}" aria-keyshortcuts="Control+Shift+Z" data-command="redo" class="{{ $toolButton }}">
                <x-crm.icon name="redo" :size="17" />
                <span class="{{ $tip }}" aria-hidden="true">{{ __('cms.editor.toolbar.redo') }} · Ctrl+Shift+Z</span>
            </button>
        </div>

        <div class="relative">
            <p x-show="empty" class="pointer-events-none absolute top-3 left-3.5 text-base text-slate-400 sm:text-[14px]" aria-hidden="true">{{ __('cms.editor.placeholder') }}</p>
            <div x-ref="editor" id="{{ $id }}" @if ($describedby) aria-describedby="{{ $describedby }}" @endif
                 @if ($invalid) aria-invalid="true" @endif class="text-base sm:text-[14px]">
                {{-- Until Tiptap loads: the text as it is (no flash of an empty box). --}}
                <div x-show="! ready" class="crm-prose px-3.5 py-3">{!! app(\App\Services\Website\RichText::class)->sanitize($content) !!}</div>
            </div>
            <span x-ref="after" tabindex="-1" class="sr-only">{{ __('cms.editor.left_editor') }}</span>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line px-3.5 py-2 text-[12.5px] text-ink-soft">
            <span x-text="@js(__('cms.editor.words'))
                .replace(':words', words).replace(':minutes', readingMinutes())" data-word-count></span>
            @if (! $images && $imagesHint)
                <span id="{{ $id }}-images-hint">{{ $imagesHint }}</span>
            @endif
        </div>

        {{-- Link dialog --}}
        <div x-cloak x-show="link.open" class="fixed inset-0 z-[80] flex items-end justify-center sm:items-center sm:p-4" x-on:keydown.escape.stop.prevent="link.open = false">
            <div class="absolute inset-0 bg-ink/45" x-on:click="link.open = false" aria-hidden="true"></div>
            {{-- Not a <form>: this field sits inside the editor's own form, and nested forms are invalid HTML (QA D1). Enter in
                 a text field applies; it never submits the outer form. --}}
            <div role="dialog" aria-modal="true" aria-labelledby="{{ $id }}-link-title" x-trap.inert.noscroll="link.open" data-rich-text-dialog="link"
                 x-on:keydown.enter="if ($event.target.matches('input')) { $event.preventDefault(); $event.stopPropagation(); saveLink(); }"
                 class="relative flex w-full flex-col gap-3 rounded-t-2xl bg-white px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:max-w-[460px] sm:rounded-2xl">
                <h2 id="{{ $id }}-link-title" class="text-[17px] font-bold" x-text="link.editing ? @js(__('cms.editor.link.edit_title')) : @js(__('cms.editor.link.title'))"></h2>
                <div>
                    <label for="{{ $id }}-link-href" class="mb-1 block text-sm font-semibold sm:text-[13px]">{{ __('cms.editor.link.address') }}</label>
                    <input id="{{ $id }}-link-href" type="url" x-model="link.href" class="{{ $dialogInput }} font-mono" autocapitalize="off" spellcheck="false"
                           x-bind:aria-describedby="link.error !== '' ? '{{ $id }}-link-hint {{ $id }}-link-error' : '{{ $id }}-link-hint'"
                           aria-describedby="{{ $id }}-link-hint" x-bind:aria-invalid="(link.error !== '').toString()">
                    <p id="{{ $id }}-link-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('cms.editor.link.hint') }}</p>
                    <p id="{{ $id }}-link-error" x-show="link.error" x-text="link.error" class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert"></p>
                </div>
                <div>
                    <label for="{{ $id }}-link-text" class="mb-1 block text-sm font-semibold sm:text-[13px]">{{ __('cms.editor.link.text') }}</label>
                    <input id="{{ $id }}-link-text" type="text" x-model="link.text" lang="{{ $locale }}" class="{{ $dialogInput }}">
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" x-on:click="saveLink()" data-action="apply-link" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('cms.editor.link.apply') }}</button>
                    <button type="button" x-on:click="link.open = false" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('crm.confirm.cancel') }}</button>
                    <button type="button" x-show="link.editing" x-on:click="removeLink()" class="ml-auto inline-flex min-h-11 cursor-pointer items-center rounded-[9px] px-3 text-[15px] font-semibold text-bad-fg hover:bg-bad-bg sm:min-h-9 sm:text-[13px]">{{ __('cms.editor.link.remove') }}</button>
                </div>
            </div>
        </div>

        {{-- Image dialog --}}
        <div x-cloak x-show="image.open" class="fixed inset-0 z-[80] flex items-end justify-center sm:items-center sm:p-4" x-on:keydown.escape.stop.prevent="if (! image.busy) image.open = false">
            <div class="absolute inset-0 bg-ink/45" x-on:click="if (! image.busy) image.open = false" aria-hidden="true"></div>
            <div role="dialog" aria-modal="true" aria-labelledby="{{ $id }}-image-title" x-trap.inert.noscroll="image.open" data-rich-text-dialog="image"
                 x-on:keydown.enter="if ($event.target.matches('input[type=text]')) { $event.preventDefault(); $event.stopPropagation(); if (! image.busy) insertImage(); }"
                 class="relative flex w-full flex-col gap-3 rounded-t-2xl bg-white px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:max-w-[460px] sm:rounded-2xl">
                <h2 id="{{ $id }}-image-title" class="text-[17px] font-bold">{{ __('cms.editor.image.title') }}</h2>
                <div>
                    <label for="{{ $id }}-image-file" class="mb-1 block text-sm font-semibold sm:text-[13px]">{{ __('cms.editor.image_file') }}</label>
                    <input id="{{ $id }}-image-file" x-ref="imageFile" type="file" accept="image/jpeg,image/png,image/webp" class="block w-full text-sm" aria-describedby="{{ $id }}-image-file-hint">
                    <p id="{{ $id }}-image-file-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('cms.editor.image.file_hint') }}</p>
                </div>
                <div>
                    <label for="{{ $id }}-image-alt" class="mb-1 block text-sm font-semibold sm:text-[13px]">{{ __('cms.editor.image.alt', ['language' => config("crm.locale_names.{$locale}")]) }}</label>
                    <input id="{{ $id }}-image-alt" type="text" x-model="image.alt" lang="{{ $locale }}" maxlength="250" x-bind:disabled="image.decorative" class="{{ $dialogInput }} disabled:bg-muted-bg" aria-describedby="{{ $id }}-image-alt-hint">
                    <p id="{{ $id }}-image-alt-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('cms.editor.image.alt_hint') }}</p>
                </div>
                <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm sm:min-h-0 sm:text-[13px]">
                    <input type="checkbox" x-model="image.decorative" class="size-4 accent-primary"> {{ __('cms.editor.image.decorative') }}
                </label>
                <div>
                    <label for="{{ $id }}-image-caption" class="mb-1 block text-sm font-semibold sm:text-[13px]">{{ __('cms.editor.image.caption') }}</label>
                    <input id="{{ $id }}-image-caption" type="text" x-model="image.caption" lang="{{ $locale }}" maxlength="250" class="{{ $dialogInput }}">
                </div>
                <p x-show="image.busy" class="text-[12.5px] text-ink-soft" role="status" x-text="@js(__('cms.editor.image.uploading')).replace(':progress', image.progress)"></p>
                <p x-show="image.error" x-text="image.error" class="text-[12.5px] font-semibold text-bad-fg" role="alert"></p>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" x-on:click="insertImage()" x-bind:disabled="image.busy" data-action="insert-image" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9 sm:text-[13px]">{{ __('cms.editor.image.insert') }}</button>
                    <button type="button" x-bind:disabled="image.busy" x-on:click="image.open = false" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('crm.confirm.cancel') }}</button>
                </div>
            </div>
        </div>
    </div>
@endif
