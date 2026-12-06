<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.purchasing') }} / {{ __('crm.nav.goods-receipts') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.goods-receipts') }}</h1>
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    @php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($filters = \App\Livewire\Crm\Purchasing\GoodsReceipts\Index::FILTERS)
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('purchasing.list.search_gr') }}"
                           aria-label="{{ __('purchasing.list.search_gr') }}" aria-describedby="gr-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="gr-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <select x-data x-on:change="const [kind, value] = $event.target.value.split(':'); kind === 'f' ? $wire.toggleFilter(value) : ($wire.set('filter', ''), $wire.filterByStatus(value))"
                    aria-label="{{ __('crm.columns.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="s:" @selected($status === '' && $filter === '')>{{ __('orders.list.all') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="s:{{ $statusOption->value }}" @selected($status === $statusOption->value && $filter === '') wire:key="status-option-{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                @endforeach
                @foreach ($filters as $filterOption)
                    <option value="f:{{ $filterOption }}" @selected($filter === $filterOption) wire:key="filter-option-{{ $filterOption }}">{{ __("purchasing.list.gr_filters.{$filterOption}") }}</option>
                @endforeach
            </select>

            <div class="hidden sm:contents">
                @foreach (array_merge([null], $statuses) as $statusOption)
                    @php($value = $statusOption?->value ?? '')
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}" class="{{ $chipClass($status === $value) }}" aria-pressed="{{ $status === $value ? 'true' : 'false' }}">
                        {{ $statusOption?->label() ?? __('orders.list.all') }}
                    </button>
                @endforeach
                @foreach ($filters as $filterOption)
                    <button type="button" wire:click="toggleFilter('{{ $filterOption }}')" wire:key="filter-chip-{{ $filterOption }}" class="{{ $chipClass($filter === $filterOption, true) }}" aria-pressed="{{ $filter === $filterOption ? 'true' : 'false' }}" data-chip="{{ $filterOption }}">
                        {{ __("purchasing.list.gr_filters.{$filterOption}") }} · {{ $this->filterCounts[$filterOption] }}
                    </button>
                @endforeach
                @include('livewire.crm.partials.sync-chips', ['for' => \App\Models\GoodsReceipt::class, 'only' => []])
            </div>
        </div>

        <div wire:loading.class="opacity-60 pointer-events-none" wire:target="search,filterByStatus,toggleFilter,clearFilters" wire:loading.attr="aria-busy">
        @if ($this->receipts->isEmpty())
            <div class="px-4 py-12 text-center" data-empty>
                <p class="font-semibold">{{ $status !== '' || $filter !== '' || \App\Services\Search\SearchTerm::isLongEnough($search) ? __('orders.list.no_match') : __('purchasing.list.empty_gr') }}</p>
                @if ($status !== '' || $filter !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('orders.list.clear_filters') }}</button>
                @endif
            </div>
        @else
            @php($rejected = fn ($receipt) => $receipt->items->contains(fn ($item) => (float) $item->qty_rejected > 0))
            @php($age = fn ($receipt) => $receipt->isWaiting() ? (int) $receipt->submitted_at->startOfDay()->diffInDays(today()) : null)
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->receipts as $receipt)
                    <li wire:key="gr-card-{{ $receipt->id }}">
                        <a href="{{ route('crm.goods-receipts.show', $receipt) }}" class="flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg" data-gr-link="{{ $receipt->id }}">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold text-primary">{{ $receipt->number }}</span>
                                    <span class="flex flex-wrap gap-1">@include('livewire.crm.purchasing.goods-receipts.partials.status-badge', ['receipt' => $receipt])</span>
                                </div>
                                <div class="mt-0.5 truncate text-sm">{{ $receipt->company?->displayName() }} · <span class="font-mono">{{ $receipt->purchaseOrder?->number }}</span></div>
                                <div class="mt-1 text-xs text-ink-soft">{{ $receipt->received_at?->translatedFormat('j M H:i') }} · {{ $receipt->receiver?->name }}@if ($age($receipt) !== null) · {{ trans_choice('purchasing.gr.waiting_days', $age($receipt), ['days' => $age($receipt)]) }}@endif</div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    <div class="px-3 pb-2" data-sync-card-line><x-crm.sync-status :document="$receipt" /></div>
                    </li>
                @endforeach
            </ul>

            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (array_values(array_filter(['number', 'po', 'supplier', 'received', 'lines', $money ? 'expenses' : null, 'status'])) as $column)
                                <th class="border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase" wire:key="col-{{ $column }}">{{ __("purchasing.list.gr_columns.{$column}") }}@if ($column === 'status')<x-crm.sync-hint :for="\App\Models\GoodsReceipt::class" />@endif</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->receipts as $receipt)
                            <tr wire:key="gr-{{ $receipt->id }}" class="border-b border-line align-top last:border-b-0 hover:bg-canvas">
                                <td class="px-3 py-3"><a href="{{ route('crm.goods-receipts.show', $receipt) }}" class="font-mono font-semibold break-all text-primary hover:underline" data-gr-link="{{ $receipt->id }}">{{ $receipt->number }}</a></td>
                                <td class="px-3 py-3 font-mono break-all">{{ $receipt->purchaseOrder?->number }}</td>
                                <td class="px-3 py-3 break-words">{{ $receipt->company?->displayName() }}</td>
                                <td class="px-3 py-3">{{ $receipt->received_at?->translatedFormat('j M H:i') }}<span class="block text-xs text-ink-soft">{{ $receipt->receiver?->name }}</span></td>
                                <td class="px-3 py-3">{{ $receipt->items->count() }}@if ($rejected($receipt)) <x-crm.badge tone="warn">{{ __('purchasing.gr.has_rejected') }}</x-crm.badge>@endif</td>
                                @if ($money)<td class="px-3 py-3">@if ($receipt->expenses_total)<x-crm.money :amount="$receipt->expenses_total" />@else — @endif</td>@endif
                                <td class="px-3 py-3"><div class="flex flex-wrap gap-1">@include('livewire.crm.purchasing.goods-receipts.partials.status-badge', ['receipt' => $receipt])</div>@if ($age($receipt) !== null)<span class="text-xs text-warn-fg">{{ trans_choice('purchasing.gr.waiting_days', $age($receipt), ['days' => $age($receipt)]) }}</span>@endif<div class="mt-1" data-sync-cell><x-crm.sync-status :document="$receipt" compact /></div>@if ($money && $receipt->provider_waiting)<span class="mt-1 block text-xs text-ink-soft">{{ __('purchasing.gr.provider_waiting') }}</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->receipts->firstItem() ?? 0, 'to' => $this->receipts->lastItem() ?? 0, 'total' => $this->receipts->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->receipts->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->receipts->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>
</div>
