{{-- The detail area's list select (S15a-2 K38): the revenue ledger (default) or one measure's items, labelled "Koʻrsatiladigan roʻyxat". Shown only when a measure has items. --}}
@php
    $listable = collect(array_merge($person['measures'] ?? [], collect($person['control'] ?? [])->where('kind', 'measure')->pluck('measure')->all()))
        ->filter(fn ($measure) => (int) ($measure['count'] ?? 0) > 0);
@endphp
@if ($listable->isNotEmpty())
    <div class="mb-3 flex flex-wrap items-center gap-2" data-kpi-list-switch>
        <label for="kpi-list-select" class="text-[13px] font-semibold text-ink-soft">{{ __('kpi_ui.items.list_label') }}</label>
        <select id="kpi-list-select" wire:model.live="measure" class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base sm:min-h-9 sm:w-auto sm:text-[13px]">
            <option value="">{{ __('kpi_ui.ledger.title') }}</option>
            @foreach ($listable as $measure)
                <option value="{{ $measure['code'] }}" wire:key="kpi-list-option-{{ $measure['code'] }}" @selected($this->measure === $measure['code'])>{{ __('kpi_ui.names.'.$measure['code']) }} · {{ trans_choice('kpi_ui.items.count', (int) $measure['count'], ['n' => (int) $measure['count']]) }}</option>
            @endforeach
        </select>
    </div>
@endif
