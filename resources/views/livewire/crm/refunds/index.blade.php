{{-- /crm/refunds (S11 spec §3.9): toolbar, table (cards below 56rem of list width), rows open the refund page. --}}
@php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($account = fn ($refund) => trim(($refund->bank_account_snapshot['bank_name'] ?? '').' '.\App\Services\Companies\BankAccounts::mask($refund->bank_account_snapshot['account_number'] ?? null)))
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.operations') }} / {{ __('crm.nav.refunds') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('refunds.list.title') }}</h1>
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('refunds.list.search') }}" aria-label="{{ __('refunds.list.search') }}"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>
            <select x-data x-on:change="const [kind, value] = $event.target.value.split(':'); kind === 'f' ? $wire.toggleFilter(value) : ($wire.set('filter', ''), $wire.filterByStatus(value))"
                    aria-label="{{ __('crm.columns.status') }}" class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base outline-none sm:hidden">
                <option value="s:">{{ __('payments.list.all') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="s:{{ $statusOption->value }}" @selected($status === $statusOption->value)>{{ $statusOption->label() }}</option>
                @endforeach
                @foreach (\App\Livewire\Crm\Refunds\Index::FILTERS as $filterOption)
                    <option value="f:{{ $filterOption }}" @selected($filter === $filterOption)>{{ __("invoices.filters.{$filterOption}") }} · {{ $this->filterCounts[$filterOption] }}</option>
                @endforeach
            </select>
            <div class="hidden sm:contents">
                @foreach (array_merge([null], $statuses) as $statusOption)
                    @php($value = $statusOption?->value ?? '')
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}" class="{{ $chipClass($status === $value) }}" aria-pressed="{{ $status === $value ? 'true' : 'false' }}">{{ $statusOption?->label() ?? __('payments.list.all') }}</button>
                @endforeach
                @foreach (\App\Livewire\Crm\Refunds\Index::FILTERS as $filterOption)
                    <button type="button" wire:click="toggleFilter('{{ $filterOption }}')" wire:key="filter-chip-{{ $filterOption }}" class="{{ $chipClass($filter === $filterOption, true) }}" aria-pressed="{{ $filter === $filterOption ? 'true' : 'false' }}" data-chip="{{ $filterOption }}">{{ __("invoices.filters.{$filterOption}") }} · {{ $this->filterCounts[$filterOption] }}</button>
                @endforeach
                @include('livewire.crm.partials.sync-chips', ['for' => \App\Models\Refund::class, 'only' => []])
            </div>
        </div>

        @if ($this->refunds->isEmpty())
            @if ($status !== '' || $filter !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('invoices.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('invoices.list.clear_filters') }}</button>
                </div>
            @else
                <div class="px-4 py-12 text-center" data-empty="none">
                    <x-crm.icon name="refunds" :size="28" class="mx-auto text-ink-soft" />
                    <p class="mt-2 font-semibold">{{ __('refunds.list.empty_title') }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('refunds.list.empty_hint') }}</p>
                </div>
            @endif
        @else
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->refunds as $refund)
                    <li wire:key="refund-card-{{ $refund->id }}">
                        <a href="{{ route('crm.refunds.show', $refund) }}" class="flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold whitespace-nowrap text-primary">{{ $refund->number }}</span>
                                    <span class="flex flex-wrap gap-1">@include('livewire.crm.refunds.partials.badges', ['refund' => $refund, 'syncBadge' => 'none'])</span>
                                </div>
                                <div class="mt-0.5 truncate text-sm">{{ $refund->company?->displayName() }}</div>
                                <div class="mt-1 flex flex-wrap justify-between gap-x-3 text-sm"><b><x-crm.money :amount="$refund->amount" /></b><span class="text-xs text-ink-soft">{{ $account($refund) }}</span></div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    <div class="px-3 pb-2" data-sync-card-line><x-crm.sync-status :document="$refund" /></div>
                    </li>
                @endforeach
            </ul>
            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]">
                    <colgroup><col class="w-[14%]"><col class="w-[15%]"><col class="w-[11%]"><col class="w-[13%]"><col class="w-[13%]"><col class="w-[10%]"><col class="w-[13%]"><col class="w-[11%]"></colgroup>
                    <thead><tr>
                        @foreach (['number', 'client', 'amount', 'account', 'reason', 'creator', 'status'] as $column)
                            <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => $column === 'amount']) wire:key="col-{{ $column }}">{{ __("refunds.columns.{$column}") }}@if ($column === 'status')<x-crm.sync-hint :for="\App\Models\Refund::class" />@endif</th>
                        @endforeach
                        </tr></thead>
                    <tbody>
                        @foreach ($this->refunds as $refund)
                            <tr wire:key="refund-{{ $refund->id }}" class="border-b border-line align-top last:border-b-0 hover:bg-canvas">
                                <td class="px-3 py-3"><a href="{{ route('crm.refunds.show', $refund) }}" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline" data-refund-link="{{ $refund->id }}">{{ $refund->number }}</a></td>
                                <td class="px-3 py-3 break-words">{{ $refund->company?->displayName() }}</td>
                                <td class="px-3 py-3 text-right font-semibold"><x-crm.money :amount="$refund->amount" :currency="false" /></td>
                                <td class="px-3 py-3 break-words">{{ $account($refund) }}</td>
                                <td class="px-3 py-3 break-words">{{ $refund->reason_code?->label() }}</td>
                                <td class="px-3 py-3 break-words text-ink-soft">{{ $refund->creator?->name }}</td>
                                <td class="px-3 py-3"><x-crm.badge :tone="$refund->status->tone()" class="break-words">{{ $refund->status->label() }}</x-crm.badge><div class="mt-1" data-sync-cell><x-crm.sync-status :document="$refund" compact /></div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->refunds->firstItem() ?? 0, 'to' => $this->refunds->lastItem() ?? 0, 'total' => $this->refunds->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->refunds->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                <button type="button" wire:click="nextPage" @disabled(! $this->refunds->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
            </div>
        </div>
    </div>
</div>
