{{--
    /crm/invoices (S11 spec §1, §3.1): toolbar (search, status chips, dashed filters; one select on phones), the table
    (cards below 56rem of list width), the "To be invoiced" queue for admin / finance (?f=to_bill), the quick view
    ?invoice= over the dimmed list.
--}}
@php($user = auth()->user())
@php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($listQuery = fn (array $extra = []) => array_filter(['q' => $search, 'status' => $status, 'f' => $filter, 'company' => $company, ...$extra]))
@php($filters = $this->filters())
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.operations') }} / {{ __('crm.nav.invoices') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('invoices.list.title') }}</h1>
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif
    @if ($notice && ! $this->selectedInvoice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif
    @if ($invoiceConflict)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-invoice-conflict>
            {{ $invoiceConflict }}
            @if ($invoiceConflictId)<a href="{{ route('crm.invoices.show', $invoiceConflictId) }}" class="ml-1 font-semibold underline">{{ __('invoices.actions.open') }}</a>@endif
        </div>
    @endif

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('invoices.list.search') }}"
                           aria-label="{{ __('invoices.list.search') }}" aria-describedby="invoices-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="invoices-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <select x-data x-on:change="const [kind, value] = $event.target.value.split(':'); kind === 'f' ? $wire.toggleFilter(value) : ($wire.set('filter', ''), $wire.filterByStatus(value))"
                    aria-label="{{ __('crm.columns.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="s:" @selected($status === '' && $filter === '')>{{ __('invoices.list.all') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="s:{{ $statusOption->value }}" @selected($status === $statusOption->value && $filter === '') wire:key="status-option-{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                @endforeach
                @foreach ($filters as $filterOption)
                    <option value="f:{{ $filterOption }}" @selected($filter === $filterOption) wire:key="filter-option-{{ $filterOption }}">{{ __("invoices.filters.{$filterOption}") }} · {{ $this->filterCounts[$filterOption] }}</option>
                @endforeach
            </select>

            <div class="hidden sm:contents">
                @if (in_array('to_bill', $filters, true))
                    <button type="button" wire:click="toggleFilter('to_bill')" wire:key="filter-chip-to_bill" class="{{ $chipClass($filter === 'to_bill', true) }}" aria-pressed="{{ $filter === 'to_bill' ? 'true' : 'false' }}" data-chip="to_bill">
                        {{ __('invoices.filters.to_bill') }} · {{ $this->filterCounts['to_bill'] }}
                    </button>
                @endif
                @foreach (array_merge([null], $statuses) as $statusOption)
                    @php($value = $statusOption?->value ?? '')
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}" class="{{ $chipClass($status === $value && $filter !== 'to_bill') }}" aria-pressed="{{ $status === $value && $filter !== 'to_bill' ? 'true' : 'false' }}">
                        {{ $statusOption?->label() ?? __('invoices.list.all') }}
                    </button>
                @endforeach
                @foreach (\App\Livewire\Crm\Invoices\Index::FILTERS as $filterOption)
                    <button type="button" wire:click="toggleFilter('{{ $filterOption }}')" wire:key="filter-chip-{{ $filterOption }}" class="{{ $chipClass($filter === $filterOption, true) }}" aria-pressed="{{ $filter === $filterOption ? 'true' : 'false' }}" data-chip="{{ $filterOption }}">
                        {{ __("invoices.filters.{$filterOption}") }} · {{ $this->filterCounts[$filterOption] }}
                    </button>
                @endforeach
            </div>
        </div>

        <div wire:loading.class="opacity-60 pointer-events-none" wire:target="search,filterByStatus,toggleFilter,clearFilters" wire:loading.attr="aria-busy">
        @if ($showQueue)
            @include('livewire.crm.invoices.partials.queue', ['rows' => $this->queue])
        @elseif ($this->invoices->isEmpty())
            @if ($status !== '' || $filter !== '' || $company !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('invoices.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('invoices.list.clear_filters') }}</button>
                </div>
            @else
                <div class="px-4 py-12 text-center" data-empty="none">
                    <x-crm.icon name="invoices" :size="28" class="mx-auto text-ink-soft" />
                    <p class="mt-2 font-semibold">{{ __('invoices.list.empty_title') }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('invoices.list.empty_hint') }}</p>
                    @if ($this->canManage)
                        <button type="button" wire:click="toggleFilter('to_bill')" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('invoices.filters.to_bill') }}</button>
                    @endif
                </div>
            @endif
        @else
            @php($basisCell = fn ($invoice) => $invoice->delivery?->number ?? $invoice->serviceTicket?->number ?? __('invoices.basis.services'))
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->invoices as $invoice)
                    <li wire:key="invoice-card-{{ $invoice->id }}">
                        <a href="{{ route('crm.invoices', $listQuery(['invoice' => $invoice->id])) }}" x-on:click.prevent="$wire.openInvoice(@js($invoice->id))" data-invoice-link="{{ $invoice->id }}"
                           @class(['flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg', 'border-l-4 border-primary bg-primary-light/60' => $selected === $invoice->id])>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold text-primary">{{ $invoice->displayNumber() }}</span>
                                    <span class="flex flex-wrap gap-1">@include('livewire.crm.invoices.partials.badges', ['invoice' => $invoice])</span>
                                </div>
                                <div class="mt-0.5 truncate text-sm text-ink">{{ $invoice->company?->displayName() }}</div>
                                <div class="mt-1 flex flex-wrap justify-between gap-x-3 text-xs text-ink-soft">
                                    <span>{{ $invoice->order?->number }} · {{ $basisCell($invoice) }}</span>
                                    <span @class(['font-semibold text-bad-fg' => $invoice->isOverdue()])>{{ $invoice->effectiveDueDate()?->translatedFormat('j M') ?? '—' }}</span>
                                </div>
                                <div class="mt-1 flex justify-between gap-3 text-sm"><b><x-crm.money :amount="$invoice->total" /></b>@if (! $invoice->isDraft())<span class="text-ink-soft">{{ __('invoices.fields.remaining') }} <x-crm.money :amount="$invoice->remaining()" :currency="false" /></span>@endif</div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    </li>
                @endforeach
            </ul>

            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]">
                    <colgroup>
                        {{-- Fits a ~950px list at 1280px (uz/ru): Status and 1C wide enough for their longest badge word
                             ("Просрочен", "Синхронизировано"), badges wrap only between words (QA m3, as the S10 list). --}}
                        <col class="w-[14%]"><col class="w-[12%]"><col class="w-[15%]"><col class="w-[10%]"><col class="w-[11%]"><col class="w-[10%]"><col class="w-[12%]"><col class="w-[16%]">
                    </colgroup>
                    <thead>
                        <tr>
                            @foreach (['number', 'client', 'basis', 'due', 'total', 'remaining', 'status', 'one_c'] as $column)
                                <th @class(['border-b border-line px-2 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => in_array($column, ['total', 'remaining'], true)]) wire:key="col-{{ $column }}">{{ __("invoices.columns.{$column}") }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->invoices as $invoice)
                            <tr wire:key="invoice-{{ $invoice->id }}" x-on:click="if (! $event.target.closest('a, button')) { $wire.openInvoice(@js($invoice->id)) }"
                                @class(['cursor-pointer border-b border-line align-top last:border-b-0 hover:bg-canvas', 'bg-primary-light/60 shadow-[inset_4px_0_0_var(--color-primary)]' => $selected === $invoice->id])>
                                <td class="px-2 py-3">
                                    <a href="{{ route('crm.invoices', $listQuery(['invoice' => $invoice->id])) }}" x-on:click.prevent="$wire.openInvoice(@js($invoice->id))" data-invoice-link="{{ $invoice->id }}" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline">{{ $invoice->displayNumber() }}</a>
                                    @if ($invoice->external_1c_number)<span class="block font-mono text-xs text-ink-soft">1C {{ $invoice->external_1c_number }}</span>@endif
                                </td>
                                <td class="px-2 py-3 break-words">{{ $invoice->company?->displayName() }}</td>
                                <td class="px-2 py-3 break-words">
                                    @if ($invoice->order && $invoice->order->isVisibleTo($user))
                                        <a href="{{ route('crm.orders.show', $invoice->order) }}" class="font-mono whitespace-nowrap text-primary hover:underline">{{ $invoice->order->number }}</a>
                                    @else
                                        <span class="font-mono whitespace-nowrap">{{ $invoice->order?->number }}</span>
                                    @endif
                                    @if ($invoice->delivery && $invoice->delivery->isVisibleTo($user))
                                        <a href="{{ route('crm.deliveries.show', $invoice->delivery) }}" class="block font-mono text-xs whitespace-nowrap text-ink-soft hover:underline">{{ $invoice->delivery->number }}</a>
                                    @elseif ($invoice->serviceTicket && $invoice->serviceTicket->isVisibleTo($user))
                                        <a href="{{ route('crm.service-tickets.show', $invoice->serviceTicket) }}" class="block font-mono text-xs whitespace-nowrap text-ink-soft hover:underline" data-ticket-link>{{ $invoice->serviceTicket->number }}</a>
                                    @else
                                        <span class="block font-mono text-xs whitespace-nowrap text-ink-soft">{{ $basisCell($invoice) }}</span>
                                    @endif
                                </td>
                                <td @class(['px-2 py-3', 'font-semibold text-bad-fg' => $invoice->isOverdue()])>
                                    {{ $invoice->effectiveDueDate()?->translatedFormat('j M Y') ?? '—' }}
                                    @if ($invoice->isOverdue())<span class="block text-xs">{{ trans_choice('invoices.due.overdue_days', $invoice->overdueDays(), ['count' => $invoice->overdueDays()]) }}</span>@endif
                                    @if ($invoice->issued_at)<span class="block text-xs font-normal text-ink-soft">{{ $invoice->issued_at->translatedFormat('j M') }}</span>@endif
                                </td>
                                <td class="px-2 py-3 text-right font-semibold"><x-crm.money :amount="$invoice->total" :currency="false" /></td>
                                <td class="px-2 py-3 text-right">@if ($invoice->isDraft() || $invoice->status === \App\Enums\ClientInvoiceStatus::Cancelled)<span class="text-ink-soft">—</span>@else<x-crm.money :amount="$invoice->remaining()" :currency="false" />@endif</td>
                                <td class="px-2 py-3"><div class="flex flex-wrap gap-1 [&>*]:max-w-full [&>*]:rounded-[9px] [&>*]:break-words"><x-crm.badge :tone="$invoice->status->tone()">{{ $invoice->status->label() }}</x-crm.badge>@if ($invoice->isOverdue())<x-crm.badge tone="warn">{{ __('invoices.overdue_short') }}</x-crm.badge>@endif</div></td>
                                <td class="px-2 py-3">
                                    @if (! $invoice->isDraft() && $invoice->sync_state !== null)
                                        <x-crm.sync-badge :state="$invoice->sync_state" :awaiting-delivery="$invoice->awaitsDeliveryInOneC()" :awaiting-order="$invoice->awaitsOrderInOneC()" class="max-w-full rounded-[9px] text-left break-words" />
                                    @else
                                        <span class="text-ink-soft">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>

        @unless ($showQueue)
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
                <span>{{ __('crm.list.showing', ['from' => $this->invoices->firstItem() ?? 0, 'to' => $this->invoices->lastItem() ?? 0, 'total' => $this->invoices->total()]) }}</span>
                <div class="flex gap-1.5">
                    <button type="button" wire:click="previousPage" @disabled($this->invoices->onFirstPage())
                            class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.previous') }}">
                        <x-crm.icon name="chevron-left" :size="14" />
                    </button>
                    <button type="button" wire:click="nextPage" @disabled(! $this->invoices->hasMorePages())
                            class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.next') }}">
                        <x-crm.icon name="chevron-right" :size="14" />
                    </button>
                </div>
            </div>
        @endunless
    </div>

    @if ($invoice = $this->selectedInvoice)
        <div class="fixed inset-0 z-[55]" wire:key="quick-view-{{ $invoice->id }}" data-quick-view
             x-data="{
                 close() {
                     const id = @js($invoice->id);
                     $wire.closeInvoice().then(() => [...document.querySelectorAll(`[data-invoice-link='${id}']`)].find((link) => link.offsetParent !== null)?.focus({ preventScroll: true }));
                 },
             }"
             x-init="$nextTick(() => $refs.heading.focus({ preventScroll: true }))"
             x-on:keydown.escape.window="if (! $store.confirm.open) { close() }">
            <div class="absolute inset-0 bg-ink/40" x-on:click="close()" aria-hidden="true"></div>
            <aside role="dialog" aria-modal="true" aria-labelledby="quick-view-title" x-trap.inert.noscroll="true"
                   class="absolute inset-y-0 right-0 flex w-full flex-col overflow-y-auto overscroll-contain bg-white pt-[env(safe-area-inset-top)] pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:w-[440px] sm:border-l sm:border-line">
                <div class="sticky top-0 z-10 flex items-start gap-2 border-b border-line bg-white px-4 py-3 sm:px-4.5">
                    <div class="min-w-0 flex-1">
                        <h2 id="quick-view-title" x-ref="heading" tabindex="-1" class="font-mono text-lg leading-tight font-bold outline-none">
                            <span class="sr-only">{{ __('invoices.list.quick_view_label') }} </span>{{ $invoice->displayNumber() }}
                        </h2>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">@include('livewire.crm.invoices.partials.badges', ['invoice' => $invoice])</div>
                        <a href="{{ route('crm.invoices.show', $invoice) }}" class="mt-1.5 inline-flex min-h-11 items-center gap-1 text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-action="open-full-page">
                            {{ __('crm.offer_ui.open_full_page') }} <x-crm.icon name="chevron-right" :size="13" />
                        </a>
                    </div>
                    <button type="button" x-on:click="close()" class="-mr-1 flex min-h-11 flex-none cursor-pointer items-center gap-1 rounded-lg px-2 text-sm font-semibold text-ink-soft hover:bg-muted-bg sm:size-9 sm:justify-center sm:px-0"
                            aria-label="{{ __('crm.offer_ui.close_quick_view') }}">
                        <x-crm.icon name="close" :size="18" /><span class="sm:sr-only">{{ __('crm.offer_ui.close_quick_view') }}</span>
                    </button>
                </div>

                @if ($notice)
                    <div class="mx-4 mt-3 rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-sm text-ok-fg sm:mx-4.5" role="status">{{ $notice }}</div>
                @endif
                @error('transition')
                    <div class="mx-4 mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-sm text-bad-fg sm:mx-4.5" role="alert">{{ $message }}</div>
                @enderror

                <div class="doc-actions mt-3 flex flex-col gap-2 px-4 sm:px-4.5">
                    @include('livewire.crm.invoices.partials.actions', ['invoice' => $invoice, 'quick' => true])
                </div>

                <div class="mt-4">
                    @include('livewire.crm.invoices.partials.sections', ['invoice' => $invoice, 'quick' => true])
                    <section class="border-t border-line">
                        <h3 class="px-4 pt-3 pb-1 text-[15px] font-bold sm:px-4.5">{{ __('crm.documents.lines') }} ({{ $invoice->items->count() }})</h3>
                        @include('livewire.crm.invoices.partials.lines', ['invoice' => $invoice])
                    </section>
                </div>
            </aside>
        </div>
    @endif
</div>
