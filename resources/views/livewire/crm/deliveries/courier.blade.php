{{--
    The courier layout of /crm/deliveries (spec §3.2): only deliveries assigned to the courier. Pending first (large
    cards: client, planned date, address + map, contact + call, instructions, line count, Complete), then the last
    30 days' completed and cancelled ones (compact; a cancelled one shows its badge, never the reason). No prices,
    totals, internal notes, order links or company cards. Refreshes every 60 s while visible.
--}}
<div wire:poll.visible.60s x-data="{ offline: false }" x-on:offline.window="offline = true" x-on:online.window="offline = false">
    <div class="mb-4">
        <h1 class="text-[22px] font-bold">{{ __('deliveries.ui.courier_title') }}</h1>
        <p class="mt-0.5 text-[12.5px] text-ink-soft" aria-live="polite">{{ __('deliveries.ui.courier.updated', ['time' => now()->format('H:i')]) }}</p>
    </div>

    <div x-show="offline" x-cloak class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="status">{{ __('deliveries.ui.courier.offline') }}</div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    @php(['pending' => $pending, 'recent' => $recent] = $this->courierDeliveries)

    @if ($pending->isEmpty() && $recent->isEmpty())
        <div class="rounded-[14px] border border-line bg-white px-4 py-12 text-center" data-empty="courier">
            <x-crm.icon name="deliveries" :size="28" class="mx-auto text-ink-soft" />
            <p class="mt-2 font-semibold">{{ __('deliveries.ui.courier.empty_title') }}</p>
            <p class="mt-1 text-sm text-ink-soft">{{ __('deliveries.ui.courier.empty_hint') }}</p>
        </div>
    @else
        @if ($pending->isNotEmpty())
            <h2 class="mb-2 text-[13px] font-bold tracking-wide text-ink-soft uppercase">{{ __('deliveries.ui.courier.pending', ['count' => $pending->count()]) }}</h2>
            <ul class="mb-6 flex flex-col gap-3">
                @foreach ($pending as $delivery)
                    @php($units = $delivery->items->groupBy(fn ($item) => (string) $item->orderItem?->unit)->map(fn ($items, $unit) => \App\Services\Documents\OfferDocument::quantity($items->sum(fn ($item) => (float) $item->qty)).' '.\App\Services\Documents\OfferDocument::unit($unit))->implode(', '))
                    @php($when = match (true) { $delivery->planned_at === null => '—', $delivery->planned_at->isToday() => __('deliveries.ui.today'), $delivery->planned_at->isTomorrow() => __('deliveries.ui.tomorrow'), default => $delivery->planned_at->translatedFormat('j M') })
                    @php($late = $delivery->planned_at?->lt(today()))
                    <li wire:key="courier-{{ $delivery->id }}">
                        <article class="rounded-[14px] border border-line bg-white p-4" data-courier-card="{{ $delivery->id }}">
                            <div class="flex items-start justify-between gap-2">
                                <h3 class="min-w-0 text-[15px] font-bold">
                                    <a href="{{ route('crm.deliveries.show', $delivery) }}" class="hover:underline"><span class="font-mono text-primary">{{ $delivery->number }}</span> <span class="block break-words">{{ $delivery->company?->displayName() }}</span></a>
                                </h3>
                                <x-crm.badge :tone="$delivery->status->tone()">{{ $delivery->status->label() }}</x-crm.badge>
                            </div>
                            <dl class="mt-3 grid gap-1.5 text-sm">
                                <div @class(['font-semibold', 'text-bad-fg' => $late])>{{ $when }}@if ($late) · {{ __('deliveries.ui.late') }}@endif</div>
                                @if ($delivery->address_text)<div class="break-words">{{ $delivery->address_text }}</div>@endif
                                @if ($delivery->contact_name)<div class="text-ink-soft">{{ $delivery->contact_name }}</div>@endif
                                <div class="text-ink-soft">{{ trans_choice('deliveries.ui.lines_count', $delivery->items->count(), ['count' => $delivery->items->count()]) }} · {{ $units }}</div>
                            </dl>
                            @if ($delivery->courier_instructions)
                                <p class="mt-3 line-clamp-2 rounded-[9px] border border-amber-200 bg-warn-bg px-3 py-2 text-[13px] text-warn-fg">{{ $delivery->courier_instructions }}</p>
                            @endif
                            <div class="mt-3 flex flex-wrap gap-2">@include('livewire.crm.deliveries.partials.contact-links', ['delivery' => $delivery])</div>
                            <a href="{{ route('crm.deliveries.complete', $delivery) }}" data-action="complete"
                               class="mt-3 inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark">
                                <x-crm.icon name="check" :size="17" /> {{ __('deliveries.ui.courier.complete') }}
                            </a>
                        </article>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($recent->isNotEmpty())
            <h2 class="mb-2 text-[13px] font-bold tracking-wide text-ink-soft uppercase">{{ __('deliveries.ui.courier.recent', ['count' => $recent->count()]) }}</h2>
            <ul class="divide-y divide-line overflow-hidden rounded-[14px] border border-line bg-white">
                @foreach ($recent as $delivery)
                    <li wire:key="courier-recent-{{ $delivery->id }}">
                        <a href="{{ route('crm.deliveries.show', $delivery) }}" class="flex min-h-11 items-center gap-3 px-4 py-3 hover:bg-canvas">
                            <div class="min-w-0 flex-1">
                                <div class="font-mono text-sm font-semibold text-primary">{{ $delivery->number }}</div>
                                <div class="truncate text-sm">{{ $delivery->company?->displayName() }}</div>
                                <div class="text-xs text-ink-soft">
                                    @if ($delivery->isCompleted())
                                        {{ $delivery->delivered_at?->translatedFormat('j M, H:i') }} · {{ __('deliveries.ui.courier.received_by', ['name' => $delivery->recipient_name]) }}
                                    @else
                                        {{ $delivery->cancelled_at?->translatedFormat('j M, H:i') }}
                                    @endif
                                </div>
                            </div>
                            <x-crm.badge :tone="$delivery->status->tone()">{{ $delivery->status->label() }}</x-crm.badge>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
