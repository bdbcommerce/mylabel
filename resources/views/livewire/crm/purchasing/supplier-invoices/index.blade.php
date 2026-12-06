<div @if ($this->isReading()) wire:poll.30s @endif>
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.purchasing') }} / {{ __('crm.nav.supplier-invoices') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.supplier-invoices') }}</h1>
        <p class="mt-1 text-[13px] text-ink-soft">{{ __('supplier_invoices.ui.list.from_group') }}</p>
    </div>

    @include('livewire.crm.purchasing.supplier-invoices.partials.tabs', ['current' => 'list'])

    @if ($groupMissing)
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-group-missing>{{ __('supplier_invoices.ui.list.group_missing') }}</div>
    @endif

    @php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($label = fn (string $filter) => __("supplier_invoices.ui.filters.{$filter}").(isset($this->filterCounts[$filter]) ? ' · '.$this->filterCounts[$filter] : ''))
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('supplier_invoices.ui.list.search') }}"
                           aria-label="{{ __('supplier_invoices.ui.list.search') }}" aria-describedby="si-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="si-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <select x-data x-on:change="const v = $event.target.value; v.startsWith('sync:') ? ($wire.set('filter', ''), $wire.set('sync', v.slice(5))) : ($wire.set('sync', ''), $wire.toggleFilter(v || '{{ $filter }}'))" aria-label="{{ __('supplier_invoices.ui.list.filter') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="" @selected($filter === '' && $sync === '')>{{ __('orders.list.all') }}</option>
                @foreach ($filters as $filterOption)
                    <option value="{{ $filterOption }}" @selected($filter === $filterOption) wire:key="filter-option-{{ $filterOption }}">{{ $label($filterOption) }}</option>
                @endforeach
                @include('livewire.crm.partials.sync-options', ['for' => \App\Models\SupplierInvoice::class])
            </select>

            <div class="hidden sm:contents">
                <button type="button" wire:click="clearFilters" class="{{ $chipClass($filter === '') }}" aria-pressed="{{ $filter === '' ? 'true' : 'false' }}">{{ __('orders.list.all') }}</button>
                @foreach ($filters as $filterOption)
                    <button type="button" wire:click="toggleFilter('{{ $filterOption }}')" wire:key="filter-chip-{{ $filterOption }}" class="{{ $chipClass($filter === $filterOption) }}" aria-pressed="{{ $filter === $filterOption ? 'true' : 'false' }}" data-chip="{{ $filterOption }}">
                        {{ $label($filterOption) }}
                    </button>
                @endforeach
                @include('livewire.crm.partials.sync-chips', ['for' => \App\Models\SupplierInvoice::class])
            </div>
        </div>

        <div wire:loading.class="opacity-60 pointer-events-none" wire:target="search,toggleFilter,clearFilters" wire:loading.attr="aria-busy">
        @if ($this->invoices->isEmpty())
            @php($filtered = $filter !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
            <div class="px-4 py-12 text-center" data-empty>
                <p class="font-semibold">{{ $filtered ? __('orders.list.no_match') : __('supplier_invoices.ui.list.empty') }}</p>
                @if ($filtered)
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('orders.list.clear_filters') }}</button>
                @endif
            </div>
        @else
            @php($poster = fn ($invoice) => $invoice->submitter?->name ?? $invoice->telegram_sender_name ?? '—')
            @php($pos = fn ($invoice) => $invoice->items->map(fn ($item) => $item->purchaseOrderItem?->purchaseOrder?->number)->filter()->unique()->values())
            @php($amount = fn ($invoice, $value) => $invoice->isUzs() ? \App\Services\Documents\OfferDocument::money($value).' '.__('crm.documents.currency') : strtoupper((string) $invoice->currency).' '.number_format((float) $value, 2, ',', ' '))
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->invoices as $invoice)
                    <li wire:key="si-card-{{ $invoice->id }}">
                        <a href="{{ route('crm.supplier-invoices.show', $invoice) }}" @class(['flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg', 'text-ink-soft' => $invoice->status === \App\Enums\SupplierInvoiceStatus::Rejected]) data-si-link="{{ $invoice->id }}">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold text-primary">{{ $invoice->number }}</span>
                                    <span class="flex flex-wrap gap-1">@include('livewire.crm.purchasing.supplier-invoices.partials.flags')</span>
                                </div>
                                <div class="mt-0.5 truncate text-sm">{{ $invoice->company?->displayName() ?? __('supplier_invoices.ui.list.no_supplier') }}</div>
                                <div class="mt-1 text-xs text-ink-soft">{{ collect([$invoice->supplier_number, $invoice->supplier_date?->format('d.m.Y'), (float) $invoice->total > 0 ? $amount($invoice, $invoice->total) : null])->filter()->implode(' · ') }}</div>
                                <div class="mt-0.5 text-xs text-ink-soft">{{ $poster($invoice) }} · {{ $invoice->created_at?->translatedFormat('j M H:i') }}</div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    <div class="px-3 pb-2" data-sync-card-line><x-crm.sync-status :document="$invoice" /></div>
                    </li>
                @endforeach
            </ul>

            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (['number', 'supplier', 'document', 'po', 'total', 'status', 'remaining'] as $column)
                                <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'w-[22%]' => $column === 'status']) wire:key="col-{{ $column }}">{{ __("supplier_invoices.ui.columns.{$column}") }}@if ($column === 'status')<x-crm.sync-hint :for="\App\Models\SupplierInvoice::class" />@endif</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->invoices as $invoice)
                            @php($numbers = $pos($invoice))
                            <tr wire:key="si-{{ $invoice->id }}" @class(['border-b border-line align-top last:border-b-0 hover:bg-canvas', 'text-ink-soft' => $invoice->status === \App\Enums\SupplierInvoiceStatus::Rejected])>
                                <td class="px-3 py-3">
                                    <a href="{{ route('crm.supplier-invoices.show', $invoice) }}" class="font-mono font-semibold break-all text-primary hover:underline" data-si-link="{{ $invoice->id }}">{{ $invoice->number }}</a>
                                    <span class="block text-xs text-ink-soft">{{ $invoice->created_at?->translatedFormat('j M H:i') }} · {{ $poster($invoice) }}</span>
                                </td>
                                <td class="px-3 py-3 break-words">{{ $invoice->company?->displayName() ?? __('supplier_invoices.ui.list.no_supplier') }}@if ($invoice->company?->tax_id || $invoice->supplier_tax_id)<span class="block text-xs text-ink-soft">{{ __('purchasing.fields.stir') }} {{ $invoice->company?->tax_id ?? $invoice->supplier_tax_id }}</span>@endif</td>
                                <td class="px-3 py-3 break-words">{{ $invoice->supplier_number ?? '—' }}<span class="block text-xs text-ink-soft">{{ $invoice->supplier_date?->format('d.m.Y') }}</span></td>
                                <td class="px-3 py-3 font-mono break-all">{{ $numbers->first() ?? '—' }}@if ($numbers->count() > 1)<span class="block font-sans text-xs text-ink-soft">{{ __('supplier_invoices.ui.list.more_pos', ['count' => $numbers->count() - 1]) }}</span>@endif</td>
                                <td class="px-3 py-3 tabular-nums">{{ (float) $invoice->total > 0 ? $amount($invoice, $invoice->total) : '—' }}</td>
                                <td class="px-3 py-3"><div class="flex flex-wrap gap-1">@include('livewire.crm.purchasing.supplier-invoices.partials.flags')</div><div class="mt-1" data-sync-cell><x-crm.sync-status :document="$invoice" compact /></div></td>
                                <td class="px-3 py-3 tabular-nums">@if (in_array($invoice->status, [\App\Enums\SupplierInvoiceStatus::Approved, \App\Enums\SupplierInvoiceStatus::PartiallyPaid, \App\Enums\SupplierInvoiceStatus::Paid], true)){{ $amount($invoice, $invoice->remaining()) }}@else — @endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>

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
    </div>
</div>
