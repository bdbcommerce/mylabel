<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.sales') }} / {{ __('crm.nav.orders') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.orders') }}</h1>
        </div>
        @can('create', \App\Models\Order::class)
            <a href="{{ route('crm.orders.create') }}" data-action="new-order"
               class="inline-flex min-h-11 w-full items-center justify-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-0 sm:w-auto sm:py-2 sm:text-[13px]">
                + {{ __('orders.new') }}
            </a>
        @endcan
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    @php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('orders.list.search') }}"
                           aria-label="{{ __('orders.list.search') }}" aria-describedby="orders-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="orders-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            {{-- Phones: one dropdown instead of a wrapping row of chips. --}}
            <select x-data x-on:change="const v = $event.target.value; v.startsWith('sync:') ? ($wire.set('status', ''), $wire.set('sync', v.slice(5))) : ($wire.set('sync', ''), $wire.set('status', v))" aria-label="{{ __('crm.columns.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="" @selected($sync === '' && $status === '')>{{ __('orders.list.all') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="{{ $statusOption->value }}" @selected($sync === '' && $status === $statusOption->value) wire:key="status-option-{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                @endforeach
                <option value="{{ $partlyFilter }}" @selected($sync === '' && $status === $partlyFilter)>{{ __('deliveries.ui.order.chip') }}</option>
                <option value="{{ $backorderFilter }}" @selected($sync === '' && $status === $backorderFilter)>{{ __('orders.list.backorder') }}</option>
                <option value="{{ $problemFilter }}" @selected($sync === '' && $status === $problemFilter)>{{ __('orders.list.one_c_problem') }}</option>
                <option value="{{ $eRejectedFilter }}" @selected($sync === '' && $status === $eRejectedFilter)>{{ __('e_documents.filter.rejected') }}</option>
                @foreach ($creditChips as $value => $label)
                    <option value="{{ $value }}" @selected($sync === '' && $status === $value)>{{ $label }}</option>
                @endforeach
                @include('livewire.crm.partials.sync-options', ['for' => \App\Models\Order::class, 'only' => ['waiting']])
            </select>

            <div class="hidden sm:contents">
                @foreach (array_merge([null], $statuses) as $statusOption)
                    @php($value = $statusOption?->value ?? '')
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}" class="{{ $chipClass($status === $value) }}" @if ($status === $value) aria-pressed="true" @else aria-pressed="false" @endif>
                        {{ $statusOption?->label() ?? __('orders.list.all') }}
                    </button>
                @endforeach
                <button type="button" wire:click="filterByStatus('{{ $partlyFilter }}')" wire:key="status-chip-partly" class="{{ $chipClass($status === $partlyFilter) }}" aria-pressed="{{ $status === $partlyFilter ? 'true' : 'false' }}" data-chip="partly-delivered">{{ __('deliveries.ui.order.chip') }}</button>
                <button type="button" wire:click="filterByStatus('{{ $backorderFilter }}')" wire:key="status-chip-backorder" class="{{ $chipClass($status === $backorderFilter, true) }}" aria-pressed="{{ $status === $backorderFilter ? 'true' : 'false' }}" data-chip="backorder">{{ __('orders.list.backorder') }}</button>
                <button type="button" wire:click="filterByStatus('{{ $problemFilter }}')" wire:key="status-chip-problem" class="{{ $chipClass($status === $problemFilter, true) }}" aria-pressed="{{ $status === $problemFilter ? 'true' : 'false' }}" data-chip="1c-problem">{{ __('orders.list.one_c_problem') }}</button>
                <button type="button" wire:click="filterByStatus('{{ $eRejectedFilter }}')" wire:key="status-chip-e-rejected" class="{{ $chipClass($status === $eRejectedFilter, true) }}" aria-pressed="{{ $status === $eRejectedFilter ? 'true' : 'false' }}" data-chip="e-rejected">{{ __('e_documents.filter.rejected') }}</button>
                @foreach ($creditChips as $value => $label)
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value }}" class="{{ $chipClass($status === $value, true) }}" aria-pressed="{{ $status === $value ? 'true' : 'false' }}" data-chip="{{ $value }}">{{ $label }}</button>
                @endforeach
                @include('livewire.crm.partials.sync-chips', ['for' => \App\Models\Order::class, 'only' => ['waiting']])
            </div>

            @include('livewire.crm.clients.partials.company-filter-chip')

            @if ($this->contractFilter)
                <div class="flex w-full flex-wrap items-center gap-2 text-[13px]" data-contract-filter>
                    <x-crm.badge tone="info">{{ __('orders.list.contract_filter', ['number' => $this->contractFilter->number]) }}</x-crm.badge>
                    <button type="button" wire:click="$set('contract', '')" class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary hover:underline sm:min-h-0">{{ __('orders.list.clear_contract') }}</button>
                </div>
            @endif
        </div>

        @if ($this->orders->isEmpty())
            @if ($status !== '' || $contract !== '' || $this->company !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('orders.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('orders.list.clear_filters') }}</button>
                </div>
            @else
                <div class="px-4 py-12 text-center" data-empty="none">
                    <x-crm.icon name="orders" :size="28" class="mx-auto text-ink-soft" />
                    <p class="mt-2 font-semibold">{{ __('orders.list.empty_title') }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('orders.list.empty_hint') }}</p>
                    @can('create', \App\Models\Order::class)
                        <a href="{{ route('crm.orders.create') }}" class="mt-3 inline-flex min-h-11 items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">+ {{ __('orders.new') }}</a>
                    @endcan
                </div>
            @endif
        @else
            {{-- Below 56rem: stacked cards; the whole card opens the quick view. --}}
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->orders as $order)
                    <li wire:key="order-card-{{ $order->id }}">
                        <a href="{{ route('crm.orders', array_filter(['q' => $search, 'status' => $status, 'contract' => $contract, 'order' => $order->id])) }}" x-on:click.prevent="$wire.openOrder(@js($order->id))" data-order-link="{{ $order->id }}"
                           @class(['flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg', 'border-l-4 border-primary bg-primary-light/60' => $selected === $order->id])>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold text-primary">{{ $order->number }}</span>
                                    <x-crm.money :amount="$order->total" class="text-sm font-semibold" />
                                </div>
                                <div class="mt-0.5 truncate text-sm text-ink">{{ $order->company?->displayName() }}</div>
                                <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                    @include('livewire.crm.orders.partials.status-badges', ['order' => $order, 'syncBadge' => 'none'])
                                    @if ($order->salesContract)
                                        <span class="font-mono text-xs text-ink-soft" title="{{ $order->salesContract->typeLabel() }}">{{ __('orders.contract.short', ['number' => $order->salesContract->number]) }}</span>
                                    @endif
                                    <span class="text-xs text-ink-soft">{{ $order->created_at?->translatedFormat('j M Y') }}</span>
                                </div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    <div class="px-3 pb-2" data-sync-card-line><x-crm.sync-status :document="$order" /></div>
                    </li>
                @endforeach
            </ul>

            <div class="hidden overflow-x-auto @4xl:block">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (array_filter(['document' => 'left', 'client' => 'left', 'status' => 'left', 'contract' => 'left', 'created' => 'left', 'manager' => $showManager ? 'left' : null, 'total' => 'right']) as $column => $align)
                                <th @class(['border-b border-line px-4.5 py-2.5 text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase', 'text-left' => $align === 'left', 'text-right' => $align === 'right']) wire:key="col-{{ $column }}">
                                    {{ __("orders.columns.{$column}") }}
                                @if ($column === 'status')<x-crm.sync-hint :for="\App\Models\Order::class" />@endif</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->orders as $order)
                            <tr wire:key="order-{{ $order->id }}" x-on:click="if (! $event.target.closest('a, button')) { $wire.openOrder(@js($order->id)) }"
                                @class(['cursor-pointer border-b border-line last:border-b-0 hover:bg-canvas', 'bg-primary-light/60 shadow-[inset_4px_0_0_var(--color-primary)]' => $selected === $order->id])>
                                <td class="px-4.5 py-3 font-mono font-semibold whitespace-nowrap">
                                    <a href="{{ route('crm.orders', array_filter(['q' => $search, 'status' => $status, 'contract' => $contract, 'order' => $order->id])) }}" x-on:click.prevent="$wire.openOrder(@js($order->id))" data-order-link="{{ $order->id }}" class="text-primary hover:underline">{{ $order->number }}</a>
                                </td>
                                <td class="max-w-64 truncate px-4.5 py-3">{{ $order->company?->displayName() }}</td>
                                <td class="px-4.5 py-3 whitespace-nowrap"><div class="flex flex-wrap items-center gap-1">@include('livewire.crm.orders.partials.status-badges', ['order' => $order, 'syncBadge' => 'none'])</div><div class="mt-1" data-sync-cell><x-crm.sync-status :document="$order" compact /></div></td>
                                <td class="px-4.5 py-3 font-mono whitespace-nowrap" title="{{ $order->salesContract?->typeLabel() }}">{{ $order->salesContract?->number ?? '—' }}</td>
                                <td class="px-4.5 py-3 whitespace-nowrap text-ink-soft">{{ $order->created_at?->translatedFormat('j M Y') }}</td>
                                @if ($showManager)
                                    <td class="max-w-48 truncate px-4.5 py-3 text-ink-soft">{{ $order->manager?->name ?? '—' }}</td>
                                @endif
                                <td class="px-4.5 py-3 text-right font-semibold"><x-crm.money :amount="$order->total" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->orders->firstItem() ?? 0, 'to' => $this->orders->lastItem() ?? 0, 'total' => $this->orders->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->orders->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->orders->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>

    {{-- Quick view: a modal panel over the dimmed list at every width (full screen on phones), as on Offers. --}}
    @if ($order = $this->selectedOrder)
        <div class="fixed inset-0 z-[55]" wire:key="quick-view-{{ $order->id }}" data-quick-view
             x-data="{
                 close() {
                     const id = @js($order->id);
                     $wire.closeOrder().then(() => [...document.querySelectorAll(`[data-order-link='${id}']`)].find((link) => link.offsetParent !== null)?.focus({ preventScroll: true }));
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
                            <span class="sr-only">{{ __('orders.quick_view_label') }} </span>{{ $order->number }}
                        </h2>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                            @include('livewire.crm.orders.partials.status-badges', ['order' => $order, 'syncBadge' => 'status'])
                            <x-crm.money :amount="$order->total" class="ml-auto text-sm font-bold" />
                        </div>
                        <a href="{{ route('crm.orders.show', $order) }}" class="mt-1.5 inline-flex min-h-11 items-center gap-1 text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-action="open-full-page">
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
                    @include('livewire.crm.orders.partials.actions', ['order' => $order, 'quick' => true])
                </div>

                <div class="mt-4">
                    @include('livewire.crm.orders.partials.sections', ['order' => $order, 'quick' => true])
                    <section class="border-t border-line">
                        <h3 class="px-4 pt-3 pb-1 text-[15px] font-bold sm:px-4.5">{{ __('crm.documents.lines') }} ({{ $order->items->count() }})</h3>
                        @include('livewire.crm.orders.partials.lines', ['order' => $order, 'quick' => true])
                    </section>
                </div>
            </aside>
        </div>
    @endif
</div>
