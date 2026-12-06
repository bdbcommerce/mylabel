<div @if ($refresh) wire:poll.30s.visible @endif>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.service') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.service-tickets') }}</h1>
        </div>
        @can('create', \App\Models\ServiceTicket::class)
            <a href="{{ route('crm.service-tickets.create') }}" class="inline-flex min-h-11 items-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-10 sm:text-[13px]" data-action="new-ticket">
                <x-crm.icon name="plus" :size="15" /> {{ __('service_ui.list.new') }}
            </a>
        @endcan
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    @php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($chipLabel = fn (string $chip) => __("service_ui.chips.{$chip}").(isset($this->chipCounts[$chip]) && $this->chipCounts[$chip] > 0 ? ' · '.$this->chipCounts[$chip] : ''))
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('service_ui.list.search') }}"
                           x-init="if (! window.matchMedia('(min-width: 640px)').matches) { $el.placeholder = @js(__('service_ui.list.search_short')) }"
                           aria-label="{{ __('service_ui.list.search') }}" aria-describedby="srv-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="srv-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <select x-data x-on:change="$wire.setFilter($event.target.value)" aria-label="{{ __('service_ui.list.filter') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                @foreach ($chips as $chip)
                    <option value="{{ $chip }}" @selected($filter === $chip) wire:key="chip-option-{{ $chip }}">{{ $chipLabel($chip) }}</option>
                @endforeach
            </select>

            <div class="hidden flex-wrap gap-2 sm:flex">
                @foreach ($chips as $chip)
                    <button type="button" wire:click="setFilter('{{ $chip }}')" wire:key="chip-{{ $chip }}" class="{{ $chipClass($filter === $chip) }}" aria-pressed="{{ $filter === $chip ? 'true' : 'false' }}" data-chip="{{ $chip }}">{{ $chipLabel($chip) }}</button>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-2">
                @include('livewire.crm.partials.sync-chips', ['for' => \App\Models\ServiceTicket::class])
            </div>
        </div>

        <div wire:loading.class="opacity-60 pointer-events-none" wire:target="search,setFilter" wire:loading.attr="aria-busy">
        @if ($this->tickets->isEmpty())
            <div class="px-4 py-12 text-center" data-empty>
                <p class="font-semibold">{{ __('service_ui.list.empty_chip', ['chip' => __("service_ui.chips.{$filter}")]) }}</p>
                <p class="mt-1 text-sm text-ink-soft">{{ __('service_ui.list.empty_hint') }}</p>
                @if ($filter !== 'open')
                    <button type="button" wire:click="setFilter('open')" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('service_ui.list.show_open') }}</button>
                @endif
            </div>
        @else
            @php($unitText = fn ($ticket) => $ticket->equipment ? $ticket->equipment->displayName() : ($ticket->isOnSite() ? \Illuminate\Support\Str::limit((string) $ticket->reported_fault, 60) : '—'))
            @php($clientText = fn ($ticket) => $ticket->isPreSale() ? __('service_ui.list.stock') : ($ticket->company?->displayName() ?? __('service_ui.list.stock')))
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->tickets as $ticket)
                    <li wire:key="srv-card-{{ $ticket->id }}">
                        <button type="button" wire:click="openTicket('{{ $ticket->id }}')" class="flex w-full cursor-pointer items-center gap-3 px-3 py-3.5 text-left active:bg-muted-bg" data-ticket-link="{{ $ticket->id }}">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold text-primary">{{ $ticket->number }}</span>
                                    <x-crm.badge :tone="$ticket->status->tone()">{{ \App\Services\ServiceTickets\TicketView::statusLabel($ticket, true) }}</x-crm.badge>
                                </div>
                                <div class="mt-0.5 truncate text-sm">{{ $clientText($ticket) }}</div>
                                <div class="mt-0.5 truncate text-[13px] text-ink-soft">{{ \App\Services\ServiceTickets\TicketView::typeShort($ticket) }} · {{ $unitText($ticket) }}@if ($ticket->equipment) · <span class="font-mono">{{ $ticket->equipment->serial_number }}</span>@endif</div>
                                <div class="mt-1 flex flex-wrap items-center gap-1">
                                    <x-crm.billing-tag :billing="$ticket->billing" />
                                    @foreach (\App\Services\ServiceTickets\TicketView::flags($ticket, auth()->user(), in_array($ticket->company_id, $this->overdueCompanies, true)) as [$flagLabel, $flagTone])
                                        <x-crm.badge :tone="$flagTone">{{ $flagLabel }}</x-crm.badge>
                                    @endforeach
                                    @if ($ticket->isPaid() && (float) $ticket->total > 0)<x-crm.money :amount="$ticket->total" class="ml-auto text-sm font-semibold" />@endif
                                </div>
                            </div>
                        </button>
                    <div class="px-3 pb-2" data-sync-card-line><x-crm.sync-status :document="$ticket" /></div>
                    </li>
                @endforeach
            </ul>

            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]" data-tickets-table>
                    <colgroup><col class="w-[15%]"><col class="w-[8%]"><col class="w-[18%]"><col class="w-[18%]"><col class="w-[12%]"><col class="w-[19%]"><col class="w-[10%]"></colgroup>
                    <thead>
                        <tr>
                            @foreach (['number', 'type', 'client', 'unit', 'technician', 'status', 'total'] as $column)
                                <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => $column === 'total']) wire:key="col-{{ $column }}">{{ __("service_ui.list.columns.{$column}") }}@if ($column === 'status')<x-crm.sync-hint :for="\App\Models\ServiceTicket::class" />@endif</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->tickets as $ticket)
                            <tr wire:key="srv-{{ $ticket->id }}" wire:click="openTicket('{{ $ticket->id }}')" class="cursor-pointer border-b border-line align-top last:border-b-0 hover:bg-canvas">
                                <td class="px-3 py-3"><a href="{{ route('crm.service-tickets.show', $ticket) }}" x-on:click.stop class="font-mono font-semibold break-all text-primary hover:underline" data-ticket-link="{{ $ticket->id }}">{{ $ticket->number }}</a>
                                    <span class="block text-xs text-ink-soft">{{ $ticket->created_at->format('d.m.Y') }} · {{ $ticket->creator?->name ?? __('service_ui.list.system') }}</span></td>
                                <td class="px-3 py-3">{{ \App\Services\ServiceTickets\TicketView::typeShort($ticket) }}</td>
                                <td class="px-3 py-3 break-words">{{ $clientText($ticket) }}
                                    <span class="block text-xs text-ink-soft">{{ $ticket->isOnSite() ? $ticket->site_address_text : $ticket->contact?->name }}</span></td>
                                <td class="px-3 py-3 break-words">{{ $unitText($ticket) }}@if ($ticket->equipment)<span class="block font-mono text-xs text-ink-soft">{{ $ticket->equipment->serial_number }}</span>@endif</td>
                                <td class="px-3 py-3">{!! $ticket->technician ? e($ticket->technician->name) : '<span class="text-warn-fg">'.e(__('service_ui.list.unassigned')).'</span>' !!}</td>
                                <td class="px-3 py-3"><div class="flex flex-wrap gap-1">@include('livewire.crm.service.tickets.partials.badges', ['ticket' => $ticket, 'overdue' => in_array($ticket->company_id, $this->overdueCompanies, true)])</div><div class="mt-1" data-sync-cell><x-crm.sync-status :document="$ticket" compact /></div></td>
                                <td class="px-3 py-3 text-right font-semibold">@if ($ticket->isPaid() && (float) $ticket->total > 0)<x-crm.money :amount="$ticket->total" :currency="false" />@elseif ($ticket->isPaid())<span class="font-normal text-ink-soft">—</span>@else<span class="font-normal text-ink-soft">{{ $ticket->billing->label() }}</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->tickets->firstItem() ?? 0, 'to' => $this->tickets->lastItem() ?? 0, 'total' => $this->tickets->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->tickets->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                <button type="button" wire:click="nextPage" @disabled(! $this->tickets->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
            </div>
        </div>
    </div>

    {{-- Quick view (C9): facts + the one next command + Open + intake receipt, over the dimmed list. --}}
    @if ($ticket = $this->selectedTicket)
        <div class="fixed inset-0 z-[55]" wire:key="quick-view-{{ $ticket->id }}" data-quick-view
             x-data="{ close() { const id = @js($ticket->id); $wire.closeTicket().then(() => [...document.querySelectorAll(`[data-ticket-link='${id}']`)].find((link) => link.offsetParent !== null)?.focus({ preventScroll: true })); } }"
             x-init="$nextTick(() => $refs.heading.focus({ preventScroll: true }))"
             x-on:keydown.escape.window="if (! $store.confirm.open) { close() }">
            <div class="absolute inset-0 bg-ink/40" x-on:click="close()" aria-hidden="true"></div>
            <aside role="dialog" aria-modal="true" aria-labelledby="quick-view-title" x-trap.inert.noscroll="true"
                   class="absolute inset-y-0 right-0 flex w-full flex-col overflow-y-auto overscroll-contain bg-white pt-[env(safe-area-inset-top)] pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:w-[440px] sm:border-l sm:border-line">
                <div class="sticky top-0 z-10 flex items-start gap-2 border-b border-line bg-white px-4 py-3 sm:px-4.5">
                    <div class="min-w-0 flex-1">
                        <h2 id="quick-view-title" x-ref="heading" tabindex="-1" class="font-mono text-lg leading-tight font-bold outline-none">{{ $ticket->number }}</h2>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">@include('livewire.crm.service.tickets.partials.badges', ['ticket' => $ticket])<x-crm.sync-status :document="$ticket" /></div>
                        <a href="{{ route('crm.service-tickets.show', $ticket) }}" class="mt-1.5 inline-flex min-h-11 items-center gap-1 text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-action="open-full-page">{{ __('crm.offer_ui.open_full_page') }} <x-crm.icon name="chevron-right" :size="13" /></a>
                    </div>
                    <button type="button" x-on:click="close()" class="-mr-1 flex min-h-11 flex-none cursor-pointer items-center gap-1 rounded-lg px-2 text-sm font-semibold text-ink-soft hover:bg-muted-bg sm:size-9 sm:justify-center sm:px-0" aria-label="{{ __('crm.offer_ui.close_quick_view') }}">
                        <x-crm.icon name="close" :size="18" /><span class="sm:sr-only">{{ __('crm.offer_ui.close_quick_view') }}</span>
                    </button>
                </div>

                @if ($notice)
                    <div class="mx-4 mt-3 rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-sm text-ok-fg sm:mx-4.5" role="status">{{ $notice }}</div>
                @endif
                @error('transition')
                    <div class="mx-4 mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-sm text-bad-fg sm:mx-4.5" role="alert">{{ $message }}</div>
                @enderror
                @if ($invoiceConflict)
                    <div class="mx-4 mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-sm text-bad-fg sm:mx-4.5" role="alert">{{ $invoiceConflict }}</div>
                @endif

                <div class="mx-4 mt-3 rounded-[11px] bg-canvas px-3 py-2.5 text-[13px] sm:mx-4.5" data-quick-facts>
                    @if ($ticket->equipment)<p class="font-semibold">{{ $ticket->equipment->displayName() }} <span class="font-mono text-ink-soft">{{ $ticket->equipment->serial_number }}</span></p>@endif
                    @if ($ticket->reported_fault)<p class="mt-1 break-words">{{ $ticket->reported_fault }}</p>@endif
                    @if ($ticket->isPaid())<p class="mt-1"><x-crm.money :amount="$ticket->total" class="font-semibold" /> {{ __('service_ui.bar.client_pays') }}@if ($ticket->approved_total !== null) · {{ __('service_ui.estimate.approved') }} <x-crm.money :amount="$ticket->approved_total" />@endif</p>@endif
                    @if ($ticket->hasUnreviewedOverride() && (\Illuminate\Support\Facades\Gate::allows('admin-only') || auth()->user()->can('service-tickets.assign')) && ($overrideReason = \App\Services\ServiceTickets\TicketView::overrideReason($ticket)))
                        <p class="mt-1 break-words text-warn-fg" data-quick-override>{{ \App\Services\ServiceTickets\TicketView::overrideLabel($ticket) }} — «{{ $overrideReason }}»</p>
                    @endif
                </div>

                <div class="doc-actions mt-3 flex flex-col gap-2 px-4 sm:px-4.5">
                    @include('livewire.crm.service.tickets.partials.actions', ['ticket' => $ticket, 'quick' => true])
                </div>

                <div class="mt-4">
                    @include('livewire.crm.service.tickets.partials.sections', ['ticket' => $ticket, 'quick' => true])
                </div>
            </aside>
        </div>
    @endif
</div>
