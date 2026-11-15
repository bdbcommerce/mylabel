{{--
    One text input of the SaaS rates form: id from the path, inline error linked by aria-describedby. `live` sends the
    value on blur (wire:model.live.blur) for fields other parts of the form depend on (keys, uz names, option codes).
    `warning` is a non-blocking remark (warn styling, not aria-invalid).
--}}
@php
    $id = 'sp-'.str_replace('.', '-', $path);
    $hint ??= null;
    $warning ??= null;
    $required ??= false;
    $numeric ??= false;
    $mono ??= false;
    $live ??= false;
    $lang ??= null;
    $describedBy = trim(($hint ? "{$id}-hint " : '').($warning ? "{$id}-warning " : '').($errors->has($path) ? "{$id}-error" : ''));
@endphp
<div>
    <label for="{{ $id }}" class="mb-1 block text-sm font-semibold sm:text-[13px]">
        {{ $label }}@if ($required)<span class="text-bad-fg" aria-hidden="true"> *</span>@endif
    </label>
    <input id="{{ $id }}" type="text" @if ($live) wire:model.live.blur="{{ $path }}" @else wire:model="{{ $path }}" @endif autocomplete="off"
           @if ($numeric) inputmode="numeric" @endif
           @if ($mono) autocapitalize="off" spellcheck="false" @endif
           @if ($lang) lang="{{ $lang }}" @endif
           @if ($required) aria-required="true" @endif
           @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
           @error($path) aria-invalid="true" @enderror
           @class(['min-h-11 w-full scroll-mt-[calc(var(--spacing-topbar)+0.5rem)] rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]', 'font-mono' => $mono])>
    @if ($hint)<p id="{{ $id }}-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ $hint }}</p>@endif
    @if ($warning)<p id="{{ $id }}-warning" class="mt-1 text-[12.5px] font-semibold text-warn-fg" data-field-warning>{{ $warning }}</p>@endif
    @error($path)<p id="{{ $id }}-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
</div>
