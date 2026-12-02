{{--
    Month / quarter picker (S15a spec §0.2, §5, K6): ‹ select ›, a labelled group, named arrow buttons, a polite live
    region announcing the choice. The select is bound to the Livewire property $model (live); the arrows call
    $previous / $next. The first option is the newest.
--}}
@props([
    'options' => [],
    'value' => '',
    'model' => 'month',
    'label' => __('kpi_ui.picker.month'),
    'previousLabel' => __('kpi_ui.picker.previous_month'),
    'nextLabel' => __('kpi_ui.picker.next_month'),
    'previous' => 'previousMonth',
    'next' => 'nextMonth',
    'announce' => '',
    'id' => 'kpi-month',
])

@php($keys = array_keys($options))
@php($position = array_search($value, $keys, true))
@php($hasOlder = $position !== false && $position < count($keys) - 1)
@php($hasNewer = $position !== false && $position > 0)
@php($arrow = 'flex size-11 flex-none cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white text-ink hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:size-9')
<div {{ $attributes->class('flex min-w-0 items-center gap-1.5') }} role="group" aria-label="{{ $label }}" data-month-picker>
    <button type="button" wire:click="{{ $previous }}" @disabled(! $hasOlder) class="{{ $arrow }}" aria-label="{{ $previousLabel }}" data-picker-prev>
        <x-crm.icon name="chevron-left" :size="16" />
    </button>
    <label for="{{ $id }}" class="sr-only">{{ $label }}</label>
    <select id="{{ $id }}" wire:model.live="{{ $model }}" data-picker-select
            class="min-h-11 min-w-0 flex-1 cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base font-semibold text-ink outline-none focus:border-primary sm:min-h-9 sm:flex-none sm:text-[13px]">
        @foreach ($options as $optionValue => $optionLabel)
            <option value="{{ $optionValue }}" wire:key="{{ $id }}-{{ $optionValue }}" @selected($optionValue === $value)>{{ $optionLabel }}</option>
        @endforeach
    </select>
    <button type="button" wire:click="{{ $next }}" @disabled(! $hasNewer) class="{{ $arrow }}" aria-label="{{ $nextLabel }}" data-picker-next>
        <x-crm.icon name="chevron-right" :size="16" />
    </button>
    <span class="sr-only" aria-live="polite">{{ $announce }}</span>
</div>
