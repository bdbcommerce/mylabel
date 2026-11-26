<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.service') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.equipment') }}</h1>
    </div>

    @php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($warrantyFlag = fn ($unit) => match (true) {
        $unit->warranty_until === null => [__('service_ui.equipment.warranty_none'), 'muted'],
        $unit->isUnderWarranty() => [__('service_ui.equipment.warranty_ok', ['date' => $unit->warranty_until->format('d.m.Y')]), 'ok'],
        default => [__('service_ui.equipment.warranty_ended', ['date' => $unit->warranty_until->format('d.m.Y')]), 'bad'],
    })
    @php($chipText = fn (string $chip) => __("service_ui.equipment.chips.{$chip}").($chip === 'test_failed' && $failedCount > 0 ? ' · '.$failedCount : ''))
    @php($originText = fn ($unit) => trim(($unit->origin?->label() ?? __('service.equipment.origins.manual')).' '.($unit->goodsReceiptItem?->goodsReceipt?->number ?? $unit->deliveryItem?->delivery?->number ?? '')))
    @php($user = auth()->user())
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft">
                    <x-crm.icon name="search" :size="14" />
                    <input wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('service_ui.equipment.search') }}" aria-label="{{ __('service_ui.equipment.search') }}"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>
            <select wire:model.live="origin" aria-label="{{ __('service_ui.equipment.origin') }}" class="min-h-11 cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]">
                <option value="">{{ __('service_ui.equipment.all_origins') }}</option>
                @foreach ($origins as $originOption)<option value="{{ $originOption->value }}">{{ $originOption->label() }}</option>@endforeach
            </select>
            <select x-data x-on:change="$wire.setFilter($event.target.value)" aria-label="{{ __('service_ui.list.filter') }}" class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base sm:hidden">
                @foreach ($chips as $chip)<option value="{{ $chip }}" @selected($filter === $chip)>{{ $chipText($chip) }}</option>@endforeach
            </select>
            <div class="hidden flex-wrap gap-2 sm:flex">
                @foreach ($chips as $chip)
                    <button type="button" wire:click="setFilter('{{ $chip }}')" wire:key="eq-chip-{{ $chip }}" class="{{ $chipClass($filter === $chip) }}" aria-pressed="{{ $filter === $chip ? 'true' : 'false' }}" data-chip="{{ $chip }}">{{ $chipText($chip) }}</button>
                @endforeach
            </div>
        </div>

        <div wire:loading.class="opacity-60" wire:target="search,setFilter,origin">
            @if ($this->units->isEmpty())
                <div class="px-4 py-12 text-center" data-empty><p class="font-semibold">{{ __('service_ui.equipment.empty') }}</p></div>
            @else
                <ul class="divide-y divide-line @4xl:hidden">
                    @foreach ($this->units as $unit)
                        @php([$flagText, $flagTone] = $warrantyFlag($unit))
                        <li wire:key="eq-card-{{ $unit->id }}">
                            <a href="{{ route('crm.equipment.show', $unit) }}" class="block px-3 py-3.5 active:bg-muted-bg" data-unit-link="{{ $unit->id }}">
                                <div class="flex flex-wrap items-center justify-between gap-2"><span class="font-mono font-semibold text-primary">{{ $unit->serial_number }}</span><x-crm.badge :tone="$unit->status->tone()">{{ $unit->status->label() }}</x-crm.badge></div>
                                <div class="mt-0.5 truncate text-sm">{{ $unit->displayName() }}</div>
                                <div class="mt-1 flex flex-wrap items-center gap-1 text-xs text-ink-soft">{{ $unit->company?->displayName() ?? __('service_ui.list.stock') }} <x-crm.badge :tone="$flagTone">{{ $flagText }}</x-crm.badge>
                                    @if ($unit->hasSerialConflict())<x-crm.badge tone="bad">{{ __('service_ui.equipment.flags.conflict') }}</x-crm.badge>@endif
                                    @if ($unit->awaitsTestDecision())<x-crm.badge tone="bad">{{ __('service_ui.equipment.flags.test_failed') }}</x-crm.badge>@endif
                                    @if ($unit->hasManualOneCTask())<x-crm.badge tone="warn">{{ __('service_ui.equipment.flags.manual_1c') }}</x-crm.badge>@endif
                                </div>
                                @if ($unit->latestServiceTicket)<div class="mt-1 text-xs text-ink-soft">{{ __('service_ui.equipment.columns.last_ticket') }}: <span class="font-mono">{{ $unit->latestServiceTicket->number }}</span> · {{ \App\Services\ServiceTickets\TicketView::statusLabel($unit->latestServiceTicket, true) }}</div>@endif
                            </a>
                        </li>
                    @endforeach
                </ul>
                <div class="hidden @4xl:block">
                    <table class="w-full table-fixed border-collapse text-[13px]">
                        <thead><tr>
                            @foreach (['serial', 'product', 'owner', 'status', 'warranty', 'last_ticket', 'origin'] as $column)
                                <th class="border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase">{{ __("service_ui.equipment.columns.{$column}") }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($this->units as $unit)
                                @php([$flagText, $flagTone] = $warrantyFlag($unit))
                                <tr wire:key="eq-{{ $unit->id }}" class="border-b border-line align-top last:border-b-0 hover:bg-canvas">
                                    <td class="px-3 py-3"><a href="{{ route('crm.equipment.show', $unit) }}" class="font-mono font-semibold break-all text-primary hover:underline" data-unit-link="{{ $unit->id }}">{{ $unit->serial_number }}</a></td>
                                    <td class="px-3 py-3 break-words">{{ $unit->displayName() }}@if ($unit->product)<span class="block font-mono text-xs text-ink-soft">{{ $unit->product->sku }}</span>@endif</td>
                                    <td class="px-3 py-3 break-words">{{ $unit->company?->displayName() ?? __('service_ui.list.stock') }}</td>
                                    <td class="px-3 py-3"><div class="flex flex-wrap gap-1"><x-crm.badge :tone="$unit->status->tone()">{{ $unit->status->label() }}</x-crm.badge>
                                        @if ($unit->hasSerialConflict())<x-crm.badge tone="bad">{{ __('service_ui.equipment.flags.conflict') }}</x-crm.badge>@endif
                                        @if ($unit->awaitsTestDecision())<x-crm.badge tone="bad">{{ __('service_ui.equipment.flags.test_failed') }}</x-crm.badge>@endif
                                        @if ($unit->tested_at)<x-crm.badge tone="ok">{{ __('service_ui.equipment.flags.tested', ['date' => $unit->tested_at->format('d.m')]) }}</x-crm.badge>@endif
                                        @if ($unit->hasManualOneCTask())<x-crm.badge tone="warn">{{ __('service_ui.equipment.flags.manual_1c') }}</x-crm.badge>@endif</div></td>
                                    <td class="px-3 py-3"><x-crm.badge :tone="$flagTone">{{ $flagText }}</x-crm.badge></td>
                                    <td class="px-3 py-3 break-words" data-last-ticket>
                                        @if ($last = $unit->latestServiceTicket)
                                            @if ($last->isVisibleTo($user))<a href="{{ route('crm.service-tickets.show', $last) }}" class="font-mono font-semibold text-primary hover:underline">{{ $last->number }}</a>@else<span class="font-mono">{{ $last->number }}</span>@endif
                                            <span class="block"><x-crm.badge :tone="$last->status->tone()">{{ \App\Services\ServiceTickets\TicketView::statusLabel($last, true) }}</x-crm.badge></span>
                                        @else
                                            <span class="text-ink-soft">—</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 break-words">{{ $originText($unit) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->units->firstItem() ?? 0, 'to' => $this->units->lastItem() ?? 0, 'total' => $this->units->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->units->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                <button type="button" wire:click="nextPage" @disabled(! $this->units->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
            </div>
        </div>
    </div>
</div>
