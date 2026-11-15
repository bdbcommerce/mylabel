{{--
    /crm/payments (S11 spec §5): toolbar (search, status chips, direction, dashed filters; one select on phones), the
    table (cards below 56rem of list width). A row opens the payment page (no quick view, Q11).
--}}
@php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.operations') }} / {{ __('crm.nav.payments') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('payments.list.title') }}</h1>
    </div>

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('payments.list.search') }}"
                           aria-label="{{ __('payments.list.search') }}" aria-describedby="payments-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="payments-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <select x-data x-on:change="const [kind, value] = $event.target.value.split(':'); kind === 'f' ? $wire.toggleFilter(value) : ($wire.set('filter', ''), $wire.filterByStatus(value))"
                    aria-label="{{ __('crm.columns.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="s:" @selected($status === '' && $filter === '')>{{ __('payments.list.all') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="s:{{ $statusOption->value }}" @selected($status === $statusOption->value && $filter === '') wire:key="status-option-{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                @endforeach
                @foreach (\App\Livewire\Crm\Payments\Index::FILTERS as $filterOption)
                    <option value="f:{{ $filterOption }}" @selected($filter === $filterOption) wire:key="filter-option-{{ $filterOption }}">{{ __("payments.filters.{$filterOption}") }} · {{ $this->filterCounts[$filterOption] }}</option>
                @endforeach
            </select>
            <select wire:change="filterByDirection($event.target.value)" aria-label="{{ __('payments.list.direction') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="" @selected($direction === '')>{{ __('payments.list.all_directions') }}</option>
                @foreach (\App\Enums\PaymentDirection::cases() as $directionOption)
                    <option value="{{ $directionOption->value }}" @selected($direction === $directionOption->value)>{{ __("payments.direction.{$directionOption->value}") }}</option>
                @endforeach
            </select>

            <div class="hidden sm:contents">
                @foreach (array_merge([null], $statuses) as $statusOption)
                    @php($value = $statusOption?->value ?? '')
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}" class="{{ $chipClass($status === $value) }}" aria-pressed="{{ $status === $value ? 'true' : 'false' }}">
                        {{ $statusOption?->label() ?? __('payments.list.all') }}
                    </button>
                @endforeach
                <span class="inline-flex overflow-hidden rounded-full border border-line" role="group" aria-label="{{ __('payments.list.direction') }}">
                    @foreach (['' => __('payments.list.all_directions'), 'incoming' => __('payments.direction.incoming'), 'outgoing' => __('payments.direction.outgoing')] as $value => $label)
                        <button type="button" wire:click="filterByDirection('{{ $value }}')" wire:key="direction-{{ $value ?: 'all' }}" aria-pressed="{{ $direction === $value ? 'true' : 'false' }}"
                                @class(['cursor-pointer px-3 py-1.5 text-[12.5px] font-semibold', 'bg-primary-light text-primary-dark' => $direction === $value, 'bg-white text-ink-soft hover:bg-muted-bg' => $direction !== $value])>{{ $label }}</button>
                    @endforeach
                </span>
                @foreach (\App\Livewire\Crm\Payments\Index::FILTERS as $filterOption)
                    <button type="button" wire:click="toggleFilter('{{ $filterOption }}')" wire:key="filter-chip-{{ $filterOption }}" class="{{ $chipClass($filter === $filterOption, true) }}" aria-pressed="{{ $filter === $filterOption ? 'true' : 'false' }}" data-chip="{{ $filterOption }}">
                        {{ __("payments.filters.{$filterOption}") }} · {{ $this->filterCounts[$filterOption] }}
                    </button>
                @endforeach
            </div>
        </div>

        <div wire:loading.class="opacity-60 pointer-events-none" wire:target="search,filterByStatus,filterByDirection,toggleFilter,clearFilters" wire:loading.attr="aria-busy">
        @if ($this->payments->isEmpty())
            @if ($filter === 'queue' && $status === '' && $direction === '' && ! \App\Services\Search\SearchTerm::isLongEnough($search))
                <div class="px-4 py-12 text-center" data-empty="queue"><p class="font-semibold">{{ __('payments.list.queue_empty') }}</p></div>
            @elseif ($status !== '' || $direction !== '' || $filter !== '' || $company !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('invoices.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('invoices.list.clear_filters') }}</button>
                </div>
            @else
                <div class="px-4 py-12 text-center" data-empty="none">
                    <x-crm.icon name="payments" :size="28" class="mx-auto text-ink-soft" />
                    <p class="mt-2 font-semibold">{{ __('payments.list.empty_title') }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('payments.list.empty_hint') }}</p>
                    @can('integrations.view')
                        <a href="{{ route('crm.sync-1c') }}" class="mt-3 inline-flex min-h-11 items-center text-sm font-semibold text-primary hover:underline sm:min-h-0">{{ __('payments.list.to_sync') }}</a>
                    @endcan
                </div>
            @endif
        @else
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->payments as $payment)
                    <li wire:key="payment-card-{{ $payment->id }}">
                        <a href="{{ route('crm.payments.show', $payment) }}" class="flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg" data-payment-link="{{ $payment->id }}">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold whitespace-nowrap text-primary">{{ $payment->number }}</span>
                                    <span class="flex flex-wrap gap-1">@include('livewire.crm.payments.partials.badges', ['payment' => $payment])</span>
                                </div>
                                <div class="mt-0.5 truncate text-sm text-ink">@include('livewire.crm.payments.partials.payer', ['payment' => $payment, 'link' => false])</div>
                                <div class="mt-1 flex flex-wrap justify-between gap-x-3 text-sm">
                                    <b><x-crm.money :amount="$payment->amount" :currency="false" /> {{ $payment->currency !== 'UZS' ? $payment->currency : '' }}</b>
                                    <span class="text-xs text-ink-soft">{{ ($payment->document_date ?? $payment->paid_at)?->translatedFormat('j M Y') }}</span>
                                </div>
                                @if ((float) $payment->unallocated_amount > 0 && $payment->status === \App\Enums\PaymentStatus::Confirmed && $payment->direction === \App\Enums\PaymentDirection::Incoming)
                                    <div class="mt-0.5 text-xs text-ink-soft">{{ __('payments.fields.unallocated') }}: <x-crm.money :amount="$payment->unallocated_amount" :currency="false" /></div>
                                @endif
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    </li>
                @endforeach
            </ul>

            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]">
                    {{-- Fits the uz headers at 1280 (“TAQSIMLANMAGAN” is one long word, Part C carried item d). --}}
                    <colgroup><col class="w-[15%]"><col class="w-[9%]"><col class="w-[20%]"><col class="w-[13%]"><col class="w-[15%]"><col class="w-[12%]"><col class="w-[16%]"></colgroup>
                    <thead>
                        <tr>
                            @foreach (['number', 'date', 'payer', 'amount', 'unallocated', 'status', 'flags'] as $column)
                                <th @class(['border-b border-line px-2 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => in_array($column, ['amount', 'unallocated'], true)]) wire:key="col-{{ $column }}">{{ __("payments.columns.{$column}") }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->payments as $payment)
                            <tr wire:key="payment-{{ $payment->id }}" class="border-b border-line align-top last:border-b-0 hover:bg-canvas">
                                <td class="px-3 py-3">
                                    <a href="{{ route('crm.payments.show', $payment) }}" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline" data-payment-link="{{ $payment->id }}">{{ $payment->number }}</a>
                                    {{-- Document numbers never break at a hyphen (Part B QA m3): one per line, each on one line. --}}
                                    @if ($payment->external_1c_number)<span class="block text-xs whitespace-nowrap text-ink-soft">1C {{ $payment->external_1c_number }}</span>@endif
                                    @if ($payment->reference)<span class="block text-xs whitespace-nowrap text-ink-soft">п/п {{ $payment->reference }}</span>@endif
                                </td>
                                <td class="px-3 py-3">{{ ($payment->document_date ?? $payment->paid_at)?->translatedFormat('j M Y') }}</td>
                                <td class="px-3 py-3 break-words">@include('livewire.crm.payments.partials.payer', ['payment' => $payment, 'link' => true])</td>
                                <td class="px-3 py-3 text-right font-semibold">
                                    <x-crm.money :amount="$payment->amount" :currency="false" />@if ($payment->currency !== 'UZS') {{ $payment->currency }}@endif
                                    @if ($payment->direction === \App\Enums\PaymentDirection::Outgoing)<span class="block text-xs font-normal text-ink-soft">{{ __('payments.direction.outgoing') }}@if ($payment->refund) <span class="font-mono whitespace-nowrap">→ {{ $payment->refund->number }}</span>@endif</span>@endif
                                </td>
                                <td class="px-3 py-3 text-right">@if ($payment->direction === \App\Enums\PaymentDirection::Incoming && $payment->status === \App\Enums\PaymentStatus::Confirmed && (float) $payment->unallocated_amount > 0)<x-crm.money :amount="$payment->unallocated_amount" :currency="false" />@else<span class="text-ink-soft">—</span>@endif</td>
                                <td class="px-3 py-3"><x-crm.badge :tone="$payment->status->tone()" class="break-words">{{ $payment->status->label() }}</x-crm.badge></td>
                                <td class="px-3 py-3"><div class="flex flex-wrap gap-1">@if ($payment->review_flag)<x-crm.badge :tone="$payment->review_flag->tone()" class="break-words" data-flag="{{ $payment->review_flag->value }}">{{ $payment->review_flag->label() }}</x-crm.badge>@else<span class="text-ink-soft">—</span>@endif</div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->payments->firstItem() ?? 0, 'to' => $this->payments->lastItem() ?? 0, 'total' => $this->payments->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->payments->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->payments->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>
</div>
