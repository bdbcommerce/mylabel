<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.sales') }} / {{ __('crm.nav.deliveries') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('deliveries.ui.list_title') }}</h1>
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    @php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($listQuery = fn (array $extra = []) => array_filter(['q' => $search, 'status' => $status, 'f' => $filter, ...$extra]))
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('deliveries.ui.list.search') }}"
                           aria-label="{{ __('deliveries.ui.list.search') }}" aria-describedby="deliveries-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="deliveries-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <select x-data x-on:change="const [kind, value] = $event.target.value.split(':'); kind === 'y' ? ($wire.set('filter', ''), $wire.set('status', ''), $wire.set('sync', value)) : ($wire.set('sync', ''), kind === 'f' ? $wire.toggleFilter(value) : ($wire.set('filter', ''), $wire.filterByStatus(value)))"
                    aria-label="{{ __('crm.columns.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="s:" @selected($status === '' && $filter === '' && $sync === '')>{{ __('orders.list.all') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="s:{{ $statusOption->value }}" @selected($status === $statusOption->value && $filter === '') wire:key="status-option-{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                @endforeach
                @foreach (\App\Livewire\Crm\Deliveries\Index::FILTERS as $filterOption)
                    <option value="f:{{ $filterOption }}" @selected($filter === $filterOption) wire:key="filter-option-{{ $filterOption }}">{{ __("deliveries.ui.filters.{$filterOption}") }}</option>
                @endforeach
                @include('livewire.crm.partials.sync-options', ['for' => \App\Models\Delivery::class, 'only' => ['waiting'], 'prefix' => 'y:'])
            </select>

            <div class="hidden sm:contents">
                @foreach (array_merge([null], $statuses) as $statusOption)
                    @php($value = $statusOption?->value ?? '')
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}" class="{{ $chipClass($status === $value) }}" aria-pressed="{{ $status === $value ? 'true' : 'false' }}">
                        {{ $statusOption?->label() ?? __('orders.list.all') }}
                    </button>
                @endforeach
                @foreach (\App\Livewire\Crm\Deliveries\Index::FILTERS as $filterOption)
                    <button type="button" wire:click="toggleFilter('{{ $filterOption }}')" wire:key="filter-chip-{{ $filterOption }}" class="{{ $chipClass($filter === $filterOption, true) }}" aria-pressed="{{ $filter === $filterOption ? 'true' : 'false' }}" data-chip="{{ $filterOption }}">
                        {{ __("deliveries.ui.filters.{$filterOption}") }} · {{ $this->filterCounts[$filterOption] }}
                    </button>
                @endforeach
                @include('livewire.crm.partials.sync-chips', ['for' => \App\Models\Delivery::class, 'only' => ['waiting']])
            </div>
        </div>

        <div wire:loading.class="opacity-60 pointer-events-none" wire:target="search,filterByStatus,toggleFilter,clearFilters" wire:loading.attr="aria-busy">
        @if ($this->deliveries->isEmpty())
            @if ($status !== '' || $filter !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('orders.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('orders.list.clear_filters') }}</button>
                </div>
            @else
                <div class="px-4 py-12 text-center" data-empty="none">
                    <x-crm.icon name="deliveries" :size="28" class="mx-auto text-ink-soft" />
                    <p class="mt-2 font-semibold">{{ __('deliveries.ui.list.empty_title') }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('deliveries.ui.list.empty_hint') }}</p>
                    @can('orders.view')
                        <a href="{{ route('crm.orders') }}" class="mt-3 inline-flex min-h-11 items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('deliveries.ui.list.to_orders') }}</a>
                    @endcan
                </div>
            @endif
        @else
            @php($courierCell = fn ($delivery) => match (true) {
                $delivery->method === \App\Enums\DeliveryMethod::Pickup => __('deliveries.ui.list.pickup_courier'),
                $delivery->courier === null => __('deliveries.ui.no_courier'),
                default => $delivery->courier->name,
            })
            @php($isLate = fn ($delivery) => $delivery->status === \App\Enums\DeliveryStatus::Pending && $delivery->planned_at !== null && $delivery->planned_at->lt(today()))
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->deliveries as $delivery)
                    <li wire:key="delivery-card-{{ $delivery->id }}">
                        <a href="{{ route('crm.deliveries', $listQuery(['delivery' => $delivery->id])) }}" x-on:click.prevent="$wire.openDelivery(@js($delivery->id))" data-delivery-link="{{ $delivery->id }}"
                           @class(['flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg', 'border-l-4 border-primary bg-primary-light/60' => $selected === $delivery->id])>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold text-primary">{{ $delivery->number }}</span>
                                    <span class="flex flex-wrap gap-1">@include('livewire.crm.deliveries.partials.badges', ['delivery' => $delivery, 'syncBadge' => 'none'])</span>
                                </div>
                                <div class="mt-0.5 truncate text-sm text-ink">{{ $delivery->company?->displayName() }}</div>
                                <div class="mt-1 text-xs text-ink-soft">
                                    {{ $delivery->method->label() }} · {{ $courierCell($delivery) }} ·
                                    <span @class(['font-semibold text-bad-fg' => $isLate($delivery)])>{{ $delivery->planned_at?->translatedFormat('j M') ?? '—' }}@if ($isLate($delivery)) · {{ __('deliveries.ui.late') }}@endif</span>
                                </div>
                                <div class="mt-1" data-sync-card-line><x-crm.sync-status :document="$delivery" /></div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    </li>
                @endforeach
            </ul>

            {{-- Fits a ~950px list at 1280px (uz/ru): the order number sits under the delivery number, text cells wrap. --}}
            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]">
                    <colgroup>
                        <col class="w-[16%]"><col class="w-[20%]"><col class="w-[13%]"><col class="w-[12%]"><col class="w-[9%]"><col class="w-[13%]"><col class="w-[17%]">
                    </colgroup>
                    <thead>
                        <tr>
                            @foreach (['number', 'client', 'method', 'courier', 'planned', 'status'] as $column)
                                <th class="border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase" wire:key="col-{{ $column }}">{{ __("deliveries.ui.columns.{$column}") }}@if ($column === 'status')<x-crm.sync-hint :for="\App\Models\Delivery::class" />@endif</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->deliveries as $delivery)
                            <tr wire:key="delivery-{{ $delivery->id }}" x-on:click="if (! $event.target.closest('a, button')) { $wire.openDelivery(@js($delivery->id)) }"
                                @class(['cursor-pointer border-b border-line align-top last:border-b-0 hover:bg-canvas', 'bg-primary-light/60 shadow-[inset_4px_0_0_var(--color-primary)]' => $selected === $delivery->id])>
                                <td class="px-3 py-3">
                                    <a href="{{ route('crm.deliveries', $listQuery(['delivery' => $delivery->id])) }}" x-on:click.prevent="$wire.openDelivery(@js($delivery->id))" data-delivery-link="{{ $delivery->id }}" class="font-mono font-semibold break-all text-primary hover:underline">{{ $delivery->number }}</a>
                                    @if ($delivery->order)<a href="{{ route('crm.orders.show', $delivery->order) }}" class="block font-mono text-xs break-all text-ink-soft hover:underline">{{ $delivery->order->number }}</a>@endif
                                </td>
                                <td class="px-3 py-3 break-words">{{ $delivery->company?->displayName() }}</td>
                                <td class="px-3 py-3 break-words">{{ $delivery->method->label() }}@if ($delivery->tracking_no)<span class="block text-xs text-ink-soft">{{ collect([$delivery->carrier_name, $delivery->tracking_no])->filter()->implode(' · ') }}</span>@endif</td>
                                <td class="px-3 py-3 break-words text-ink-soft">{{ $courierCell($delivery) }}</td>
                                <td @class(['px-3 py-3', 'font-semibold text-bad-fg' => $isLate($delivery)])>{{ $delivery->planned_at?->translatedFormat('j M') ?? '—' }}@if ($isLate($delivery))<span class="block text-xs">{{ __('deliveries.ui.late') }}</span>@endif</td>
                                <td class="px-3 py-3"><div class="flex flex-wrap gap-1 [&>*]:max-w-full [&>*]:rounded-[9px] [&>*]:[overflow-wrap:anywhere]"><x-crm.badge :tone="$delivery->status->tone()">{{ $delivery->status->label() }}</x-crm.badge>@if ($delivery->status === \App\Enums\DeliveryStatus::Pending && $delivery->courierLacksAccess())<x-crm.badge tone="warn">{{ __('deliveries.ui.courier_no_access') }}</x-crm.badge>@endif</div><div class="mt-1" data-sync-cell><x-crm.sync-status :document="$delivery" compact /></div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->deliveries->firstItem() ?? 0, 'to' => $this->deliveries->lastItem() ?? 0, 'total' => $this->deliveries->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->deliveries->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->deliveries->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>

    @if ($delivery = $this->selectedDelivery)
        <div class="fixed inset-0 z-[55]" wire:key="quick-view-{{ $delivery->id }}" data-quick-view
             x-data="{
                 close() {
                     const id = @js($delivery->id);
                     $wire.closeDelivery().then(() => [...document.querySelectorAll(`[data-delivery-link='${id}']`)].find((link) => link.offsetParent !== null)?.focus({ preventScroll: true }));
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
                            <span class="sr-only">{{ __('deliveries.ui.quick_view_label') }} </span>{{ $delivery->number }}
                        </h2>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">@include('livewire.crm.deliveries.partials.badges', ['delivery' => $delivery, 'syncBadge' => 'status'])</div>
                        <a href="{{ route('crm.deliveries.show', $delivery) }}" class="mt-1.5 inline-flex min-h-11 items-center gap-1 text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-action="open-full-page">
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
                    @include('livewire.crm.deliveries.partials.actions', ['delivery' => $delivery, 'quick' => true])
                </div>

                <div class="mt-4">
                    @include('livewire.crm.deliveries.partials.sections', ['delivery' => $delivery, 'quick' => true])
                    <section class="border-t border-line">
                        <h3 class="px-4 pt-3 pb-1 text-[15px] font-bold sm:px-4.5">{{ __('crm.documents.lines') }} ({{ $delivery->items->count() }})</h3>
                        @include('livewire.crm.deliveries.partials.lines', ['delivery' => $delivery])
                    </section>
                </div>
            </aside>
        </div>
    @endif
</div>
