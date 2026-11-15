{{-- Price agreements list (S8 spec §8, screen 5). --}}
@php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.sales') }} / {{ __('crm.nav.price-agreements') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.price-agreements') }}</h1>
        <p class="mt-1 text-[13px] text-ink-soft">{{ __('agreements.list_hint') }}</p>
    </div>

    <div class="overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft">
                    <x-crm.icon name="search" :size="14" />
                    <input wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('agreements.search') }}" aria-label="{{ __('agreements.search') }}" aria-describedby="pa-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="pa-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>
            <select wire:model.live="filter" aria-label="{{ __('agreements.columns.status') }}" class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base sm:hidden">
                <option value="">{{ __('agreements.chips.all') }}</option>
                @foreach (\App\Livewire\Crm\PriceAgreements\Index::FILTERS as $chip)
                    <option value="{{ $chip }}">{{ __('agreements.chips.'.$chip) }}</option>
                @endforeach
            </select>
            <div class="hidden flex-wrap gap-2 sm:flex" role="group" aria-label="{{ __('agreements.columns.status') }}">
                @foreach (array_merge([''], \App\Livewire\Crm\PriceAgreements\Index::FILTERS) as $chip)
                    <button type="button" wire:click="setFilter('{{ $chip }}')" wire:key="pa-chip-{{ $chip ?: 'all' }}" class="{{ $chipClass($filter === $chip, $chip === 'ending') }}" aria-pressed="{{ $filter === $chip ? 'true' : 'false' }}" data-chip="{{ $chip ?: 'all' }}">{{ __('agreements.chips.'.($chip ?: 'all')) }}</button>
                @endforeach
            </div>
            <button type="button" wire:click="$toggle('mine')" class="{{ $chipClass($mine) }}" aria-pressed="{{ $mine ? 'true' : 'false' }}" data-chip="mine">{{ __('agreements.chips.mine') }}</button>
        </div>

        @if ($this->agreements->isEmpty())
            <div class="px-4 py-12 text-center" data-empty>
                <x-crm.icon name="price-agreements" :size="28" class="mx-auto text-ink-soft" />
                <p class="mt-2 font-semibold">{{ $filter !== '' || $mine || \App\Services\Search\SearchTerm::isLongEnough($search) ? __('agreements.empty_filtered') : __('agreements.empty') }}</p>
                <p class="mt-1 text-sm text-ink-soft">{{ __('agreements.empty_hint') }}</p>
            </div>
        @else
            @include('livewire.crm.price-agreements.partials.table', ['agreements' => $this->agreements, 'showClient' => true, 'flagged' => $this->flagged ?: ['_' => 0]])
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->agreements->firstItem() ?? 0, 'to' => $this->agreements->lastItem() ?? 0, 'total' => $this->agreements->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->agreements->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                <button type="button" wire:click="nextPage" @disabled(! $this->agreements->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
            </div>
        </div>
    </div>
</div>
