{{--
    The signed handover slip photo picker (Q8; the delivery-photo pattern of S10): a styled "Surat tanlash" button
    (hidden native input), the picked files with × to drop one, the "N / 3" count and errors. $field: slipPhotos
    (picked before "Topshirildi…", saved with it) or morePhotos (added after the handover, saved by $save).
--}}
@php($max = (int) config('crm.service.slip_photos.max', 3))
@php($picked = $picked ?? [])
@php($room = $max - $existing - count($picked))
<div class="rounded-[11px] border border-dashed border-line px-3 py-2.5 text-sm sm:text-[13px]" data-slip-upload="{{ $field }}">
    <p class="font-semibold">{{ __('service_ui.handover.photos_title') }} <span class="font-normal text-ink-soft">· {{ __('service_ui.handover.photos_optional', ['count' => $existing + count($picked), 'max' => $max]) }}</span></p>
    <p class="text-[12.5px] text-ink-soft" id="{{ $field }}-hint">{{ __('service_ui.handover.photos_upload') }}</p>
    @if ($picked !== [])
        <ul class="mt-2 flex flex-wrap gap-2">
            @foreach ($picked as $index => $photo)
                <li class="flex items-center gap-1 rounded-[9px] border border-line bg-white py-0.5 pr-0.5 pl-2 text-[13px]" wire:key="{{ $field }}-{{ $index }}">
                    <x-crm.icon name="image" :size="14" class="text-ink-soft" />
                    <span class="max-w-40 truncate">{{ $photo->getClientOriginalName() }}</span>
                    <button type="button" wire:click="dropPhoto('{{ $field }}', {{ $index }})" class="flex size-11 cursor-pointer items-center justify-center rounded-lg hover:bg-muted-bg sm:size-8"
                            aria-label="{{ __('service_ui.handover.photo_remove', ['name' => $photo->getClientOriginalName()]) }}" data-drop-photo><x-crm.icon name="close" :size="14" /></button>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($room > 0)
        <label class="mt-2 inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary sm:min-h-9">
            <x-crm.icon name="camera" :size="16" /> {{ __('service_ui.handover.photos_pick') }}
            <input type="file" multiple accept="image/jpeg,image/png,image/webp" wire:model="{{ $field }}" class="sr-only" aria-describedby="{{ $field }}-hint" data-slip-input>
        </label>
    @endif
    <p wire:loading wire:target="{{ $field }}" class="mt-1 text-[12.5px] text-ink-soft" role="status">{{ __('service_ui.handover.photos_uploading') }}</p>
    @error($field === 'slipPhotos' ? 'photos' : 'morePhotos')<p class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
    @error($field.'.*')<p class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
    @if (! empty($save) && $picked !== [])
        <button type="button" wire:click="{{ $save }}" wire:loading.attr="disabled" class="mt-2 inline-flex min-h-11 w-full cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9" data-action="save-photos">{{ __('service_ui.handover.photos_save') }}</button>
    @endif
</div>
