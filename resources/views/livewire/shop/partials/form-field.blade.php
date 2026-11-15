{{-- One text field of a shop lead form: label (+ "optional"), input or textarea, hint, inline error; aria-invalid and
     aria-describedby follow the error. $prefix, $field, $label; optional: $type (text|tel|textarea), $optional, $hint,
     $attrs (extra input attributes as a string, e.g. autocomplete), $autofocus. --}}
@php
    $id = "{$prefix}-{$field}";
    $hasError = $errors->has($field);
    $describedBy = trim((isset($hint) ? "{$id}-hint " : '').($hasError ? "{$id}-err" : ''));
    $type ??= 'text';
    $optional ??= false;
    $attrs ??= '';
@endphp
<div class="field">
    <label for="{{ $id }}">{{ $label }} @if ($optional)<span class="opt">— {{ __('shop.request_page.optional') }}</span>@endif</label>
    @if ($type === 'textarea')
        <textarea class="input" id="{{ $id }}" wire:model="{{ $field }}" rows="3" {!! $attrs !!}
                  @unless ($optional) required aria-required="true" @endunless
                  @if ($hasError) aria-invalid="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif></textarea>
    @else
        <input class="input" id="{{ $id }}" type="{{ $type }}" wire:model="{{ $field }}" {!! $attrs !!} @if (! empty($autofocus)) data-autofocus @endif
               @unless ($optional) required aria-required="true" @endunless
               @if ($hasError) aria-invalid="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
    @endif
    @isset($hint)<p class="hint" id="{{ $id }}-hint">{{ $hint }}</p>@endisset
    @error($field)<p class="field-error" id="{{ $id }}-err">{{ $message }}</p>@enderror
</div>
