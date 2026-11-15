{{--
    UZ / RU / EN completeness chips (S6; usable for categories later). states: locale => complete | partial | missing
    (or empty). Green = complete, amber = partial, struck grey = missing (hidden in that language). The colour is never
    the only signal: each chip carries sr text ("Russian: missing").
--}}
@props(['states'])

<ul {{ $attributes->merge(['class' => 'flex flex-wrap gap-1']) }} aria-label="{{ __('cms.lang_chips.label') }}">
    @foreach ($states as $locale => $state)
        @php($state = $state === 'empty' ? 'missing' : $state)
        <li @class([
                'inline-flex items-center rounded-md px-1.5 py-px font-mono text-[11px] font-bold',
                'bg-ok-bg text-ok-fg' => $state === 'complete',
                'bg-warn-bg text-warn-fg' => $state === 'partial',
                'bg-muted-bg text-slate-400 line-through' => $state === 'missing',
            ]) data-lang-chip="{{ $locale }}" data-state="{{ $state }}">
            <span aria-hidden="true">{{ strtoupper($locale) }}</span>
            <span class="sr-only">{{ __("cms.languages.{$locale}") }}: {{ __("cms.lang_chips.{$state}") }}</span>
        </li>
    @endforeach
</ul>
