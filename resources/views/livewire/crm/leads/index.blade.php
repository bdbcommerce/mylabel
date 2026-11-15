<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.leads') }} / {{ __('crm.nav.leads') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.leads') }}</h1>
    </div>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice }}</div>
    @endif
    @if ($error)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-error>{{ $error }}</div>
    @endif

    @php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('leads.list.search') }}"
                           aria-label="{{ __('leads.list.search') }}" aria-describedby="leads-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="leads-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            {{-- Phones: the status chips become one dropdown. --}}
            <select wire:model.live="status" aria-label="{{ __('leads.fields.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="">{{ __('leads.list.all') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="{{ $statusOption->value }}" wire:key="status-option-{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                @endforeach
            </select>
            <div class="hidden sm:contents">
                @foreach (array_merge([null], $statuses) as $statusOption)
                    @php($value = $statusOption?->value ?? '')
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}"
                            class="{{ $chipClass($status === $value) }}" aria-pressed="{{ $status === $value ? 'true' : 'false' }}">{{ $statusOption?->label() ?? __('leads.list.all') }}</button>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('leads.list.filters') }}">
                @foreach (['unassigned', 'mine', 'unread'] as $filter)
                    <button type="button" wire:click="toggleFilter('{{ $filter }}')" wire:key="filter-{{ $filter }}" data-chip="{{ $filter }}"
                            class="{{ $chipClass($$filter, true) }}" aria-pressed="{{ $$filter ? 'true' : 'false' }}">{{ __("leads.list.{$filter}") }}</button>
                @endforeach
            </div>
        </div>

        @if ($this->leads->isEmpty())
            @if ($filtered)
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('leads.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('leads.list.clear_filters') }}</button>
                </div>
            @else
                <x-crm.empty-state icon="leads" :title="__('leads.list.empty_title')" :hint="__('leads.list.empty_hint')" data-empty="none" />
            @endif
        @else
            {{-- Below 56rem: cards. --}}
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->leads as $lead)
                    @include('livewire.crm.leads.partials.row', ['lead' => $lead, 'layout' => 'card', 'telegram' => $this->telegram[$lead->id] ?? null])
                @endforeach
            </ul>

            {{-- relative: absolutely positioned screen-reader text inside the cells stays clipped by the scroller. --}}
            <div class="relative hidden overflow-x-auto @4xl:block">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (['lead', 'last_message', 'status', 'manager', 'activity', 'actions'] as $column)
                                <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase']) wire:key="col-{{ $column }}">
                                    @if ($column === 'actions')<span class="sr-only">{{ __('leads.list.columns.actions') }}</span>@else{{ __("leads.list.columns.{$column}") }}@endif
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->leads as $lead)
                            @include('livewire.crm.leads.partials.row', ['lead' => $lead, 'layout' => 'row', 'telegram' => $this->telegram[$lead->id] ?? null])
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->leads->firstItem() ?? 0, 'to' => $this->leads->lastItem() ?? 0, 'total' => $this->leads->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->leads->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->leads->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>
</div>
