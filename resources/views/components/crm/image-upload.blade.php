{{--
    An image slot (S6): preview, Choose / Replace (a Livewire upload into `model`), optional Remove (`removeModel`, a
    boolean property), a progress line while uploading, the hint, a warning (e.g. "smaller than recommended", never an
    error) and the field error. ratio: CSS aspect ratio of the preview. Without `editable` only the picture shows.
--}}
@props(['model', 'id', 'label', 'url' => null, 'ratio' => '16/9', 'hint' => null, 'warning' => null, 'required' => false, 'editable' => true, 'removeModel' => null, 'canRemove' => false])

<div {{ $attributes->merge(['class' => 'flex flex-col gap-2']) }}
     x-data="{ uploading: false, progress: 0 }"
     x-on:livewire-upload-start="uploading = true; progress = 0; $dispatch('crm-uploading', { busy: true })"
     x-on:livewire-upload-finish="uploading = false; $dispatch('crm-uploading', { busy: false })"
     x-on:livewire-upload-cancel="uploading = false; $dispatch('crm-uploading', { busy: false })"
     x-on:livewire-upload-error="uploading = false; $dispatch('crm-uploading', { busy: false })"
     x-on:livewire-upload-progress="progress = $event.detail.progress">
    <span class="block text-sm font-semibold sm:text-[13px]" id="{{ $id }}-label">
        {{ $label }}@if ($required)<span class="text-bad-fg" aria-hidden="true">*</span>@endif
    </span>
    <div class="flex flex-wrap items-start gap-3">
        <div class="w-40 max-w-full flex-none overflow-hidden rounded-lg border border-line bg-muted-bg" style="aspect-ratio: {{ $ratio }}">
            @if ($url)
                <img src="{{ $url }}" alt="" class="size-full object-cover" data-image-preview="{{ $id }}">
            @else
                <span class="flex size-full items-center justify-center text-slate-400"><x-crm.icon name="image" :size="22" /></span>
            @endif
        </div>
        <div class="flex min-w-0 flex-1 flex-col gap-1.5">
            @if (! $url)
                <span class="text-[12.5px] font-semibold text-ink-soft">{{ __('cms.upload.none') }}</span>
            @endif
            @if ($hint)
                <p id="{{ $id }}-hint" class="text-[12.5px] text-ink-soft">{{ $hint }}</p>
            @endif
            @if ($editable)
                <div class="flex flex-wrap items-center gap-2">
                    <label for="{{ $id }}" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary sm:min-h-9 sm:text-[13px]">
                        {{ $url ? __('cms.upload.replace') : __('cms.upload.choose') }}
                        <input id="{{ $id }}" type="file" wire:model="{{ $model }}" accept="image/jpeg,image/png,image/webp" class="sr-only"
                               aria-describedby="{{ $id }}-label {{ $hint ? $id.'-hint' : '' }} @error($model) {{ $id }}-error @enderror">
                    </label>
                    @if ($removeModel && $canRemove)
                        <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm sm:min-h-0 sm:text-[13px]">
                            <input type="checkbox" wire:model.live="{{ $removeModel }}" class="size-4 accent-primary" data-remove-image="{{ $id }}"> {{ __('cms.upload.remove') }}
                        </label>
                    @endif
                </div>
                <p x-show="uploading" x-cloak class="text-[12.5px] text-ink-soft" role="status" x-text="@js(__('cms.upload.progress')).replace(':progress', progress)"></p>
            @endif
            @if ($warning)
                <p class="rounded-lg bg-warn-bg px-2.5 py-1.5 text-[12.5px] text-warn-fg" data-image-warning="{{ $id }}">{{ $warning }}</p>
            @endif
            @error($model)<p id="{{ $id }}-error" class="text-[12.5px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
        </div>
    </div>
</div>
