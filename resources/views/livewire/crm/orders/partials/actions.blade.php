{{--
    An order's commands (user decisions 2026-10-21), shared by the order page and the list's quick view ($quick).
    New: Edit order · Accept order… · Print · PDF · Cancel order…. Accepted: Mark as completed… (service-only orders
    only, S10; orders with goods finish through their deliveries) · Print · PDF · Cancel order… (disabled with the
    reason while a pending/shipped delivery or a client invoice exists). Delivered / cancelled:
    Print · PDF only. Finance: Print · PDF only. The destructive command is last, behind a separator. Every
    confirmation is x-crm.confirm-modal; each command is re-checked on the server (OrderPanelActions).
--}}
@php($quick = $quick ?? false)
@php($statusEnum = \App\Enums\OrderStatus::class)
@php($warehouse = \App\Models\Warehouse::find(app(\App\Services\Pricing\StockAvailability::class)->defaultWarehouseId())?->code ?? '—')
@php($activeReservations = $order->status === $statusEnum::Accepted ? $order->items->sum(fn ($item) => $item->relationLoaded('reservations') ? $item->reservations->where('status', \App\Enums\ReservationStatus::Active)->count() : 0) : 0)
@php($shortItems = $order->items->where('is_backorder', true))
@php($oneCConfigured = \App\Enums\OneCSyncType::Orders->isConfigured())
@php($cancelBlocked = auth()->user()->can('cancel', $order) ? $order->cancelBlockedReason() : null)

@if ($order->needsManualOneCCancel())
    <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg" role="note" data-cancel-in-1c>
        <p class="font-semibold">{{ __('orders.one_c.cancel_by_hand_title') }}</p>
        <p class="mt-0.5">{{ __('orders.one_c.cancel_by_hand_body', ['number' => $order->external_1c_number ?? $order->number]) }}</p>
    </div>
@endif

@if (in_array($order->status, [$statusEnum::Accepted, $statusEnum::Delivered], true) && ! $oneCConfigured)
    <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg" role="note" data-one-c-manual>
        {{ __('orders.one_c.not_connected') }}
        @can('admin-only')
            <a href="{{ route('crm.sync-1c') }}" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('orders.one_c.open_sync') }}</a>
        @endcan
    </div>
@endif

@can('update', $order)
    <x-crm.panel-action :variant="$quick ? 'primary' : 'secondary'" icon="edit" :label="__('orders.actions.edit')" :href="route('crm.orders.edit', $order)" data-action="edit" />
@endcan

{{-- S11 Part C: the credit block, checked when the page renders. --}}
@php($creditCheck = $order->status === $statusEnum::New && $order->company && (auth()->user()->can('accept', $order) || auth()->user()->hasAnyRole(['admin', 'finance'])) ? \App\Services\Payments\CreditPosition::check($order->company, $order) : null)

{{-- User 2026-12-06: lines with no price (0 not typed by hand) block Accept, "Accept anyway" too; the server refuses it. --}}
@php($unpricedCount = $order->status === $statusEnum::New ? \App\Services\Documents\UnpricedLines::count($order->items) : 0)
@can('accept', $order)
    @if ($unpricedCount > 0)
        <x-crm.panel-action :variant="$quick ? 'secondary' : 'primary'" icon="check" :label="__('orders.actions.accept')" data-action="accept" disabled aria-describedby="accept-unpriced-{{ $quick ? 'q' : 'p' }}" />
        <p id="accept-unpriced-{{ $quick ? 'q' : 'p' }}" class="-mt-1 px-1 text-[12.5px] text-ink-soft" data-accept-unpriced>
            {{ \App\Services\Documents\UnpricedLines::orderMessage($unpricedCount) }}
            @can('update', $order)
                <a href="{{ route('crm.orders.edit', $order) }}" class="ml-1 inline-flex min-h-11 items-center font-semibold text-primary underline sm:min-h-0" data-action="fix-unpriced">{{ __('unpriced.fix_editor') }}</a>
            @endcan
        </p>
    @elseif ($creditCheck && $creditCheck['blocked'])
        <x-crm.panel-action :variant="$quick ? 'secondary' : 'primary'" icon="check" :label="__('orders.actions.accept')" data-action="accept" disabled aria-describedby="credit-block-{{ $quick ? 'q' : 'p' }}" />
    @else
        <x-crm.panel-action :variant="$quick ? 'secondary' : 'primary'" icon="check" :label="__('orders.actions.accept')" data-action="accept"
                            x-on:click="crmAcceptOrder($wire, $el)" wire:loading.attr="disabled" />
    @endif
@endcan

@if ($creditCheck)
    @include('livewire.crm.orders.partials.credit-block', ['order' => $order, 'quick' => $quick, 'creditCheck' => $creditCheck])
@endif

{{-- S10: deliveries start from the order; Reduce / Close remaining on accepted orders with goods. --}}
@if ($order->status === $statusEnum::Accepted && ! $order->isServiceOnly())
    @if (auth()->user()->can('deliveries.manage'))
        @php($createDelivery = \Illuminate\Support\Facades\Gate::inspect('create', [\App\Models\Delivery::class, $order]))
        @if ($createDelivery->allowed())
            <x-crm.panel-action variant="primary" icon="truck" :label="__('deliveries.ui.actions.new')" :href="route('crm.deliveries.create', $order)" data-action="new-delivery" />
        @else
            <x-crm.panel-action icon="truck" :label="__('deliveries.ui.actions.new')" data-action="new-delivery" disabled aria-describedby="new-delivery-blocked-{{ $quick ? 'q' : 'p' }}" />
            <p id="new-delivery-blocked-{{ $quick ? 'q' : 'p' }}" class="-mt-1 px-1 text-[12.5px] text-ink-soft">{{ $createDelivery->message() }}</p>
        @endif
    @endif
    @can('reduceLines', $order)
        @php($nothingAccepted = collect($order->lineQuantities())->every(fn ($line) => ! $line['goods'] || $line['accepted'] == 0))
        <div class="grid grid-cols-2 gap-2">
            <x-crm.panel-action icon="minus" :label="__('deliveries.ui.actions.reduce')" :href="route('crm.orders.reduce', $order)" data-action="reduce" />
            @if ($nothingAccepted)
                <x-crm.panel-action :label="__('deliveries.ui.actions.close_remaining')" data-action="close-remaining" disabled aria-describedby="close-remaining-blocked-{{ $quick ? 'q' : 'p' }}" />
            @else
                <x-crm.panel-action :label="__('deliveries.ui.actions.close_remaining')" :href="route('crm.orders.reduce', ['order' => $order, 'mode' => 'close'])" data-action="close-remaining" />
            @endif
        </div>
        @if ($nothingAccepted)
            <p id="close-remaining-blocked-{{ $quick ? 'q' : 'p' }}" class="-mt-1 px-1 text-[12.5px] text-ink-soft">{{ __('deliveries.ui.order.nothing_accepted_hint') }}</p>
        @endif
    @endcan
@endif

@can('complete', $order)
    <x-crm.panel-action variant="primary" icon="check" :label="__('orders.actions.complete')" :hint="__('orders.actions.complete_hint')" data-action="complete"
                        wire-action="completeOrder"
                        :confirm-title="__('orders.complete.title', ['number' => $order->number])"
                        :confirm-body="__('orders.complete.body')"
                        :confirm-label="__('orders.complete.confirm')"
                        :confirm-busy="__('orders.complete.busy')"
                        :confirm-note="$oneCConfigured ? __('orders.complete.one_c_auto') : __('orders.one_c.not_connected')" />
@endcan

<div class="mt-1">
    <div class="mb-1.5 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('orders.customer_document') }}</div>
    <div class="grid grid-cols-2 gap-2">
        <x-crm.panel-action icon="printer" :label="__('crm.offer_ui.print')" :href="route('crm.orders.print', $order)" target="_blank" rel="noopener" data-action="print" />
        <x-crm.panel-action icon="download" :label="__('crm.offer_ui.pdf')" :href="route('crm.orders.pdf', $order)" data-action="pdf" data-guard-skip />
    </div>
</div>

@can('cancel', $order)
    <div class="mt-1 border-t border-dashed border-line pt-3">
        @if ($cancelBlocked)
            <x-crm.panel-action variant="danger" icon="close" :label="__('orders.actions.cancel')" data-action="cancel" disabled aria-describedby="cancel-blocked-{{ $quick ? 'q' : 'p' }}" />
            <p id="cancel-blocked-{{ $quick ? 'q' : 'p' }}" class="mt-1 px-1 text-[12.5px] text-ink-soft" data-cancel-blocked>{{ $cancelBlocked }}</p>
        @else
            <x-crm.panel-action variant="danger" icon="close" :label="__('orders.actions.cancel')" data-action="cancel"
                                wire-action="cancelOrder"
                                :confirm-title="__('orders.cancel.title', ['number' => $order->number])"
                                :confirm-body="collect([
                                    $order->status === $statusEnum::New ? __('orders.cancel.body_new') : trans_choice('orders.cancel.body_accepted', $activeReservations, ['count' => $activeReservations, 'warehouse' => $warehouse]),
                                    $order->salesContract ? __('orders.cancel.contract_stays', ['number' => $order->salesContract->number]) : null,
                                    filled($order->external_1c_id) ? __('orders.cancel.in_1c') : null,
                                ])->filter()->implode(' ')"
                                :confirm-label="__('orders.cancel.confirm')"
                                :confirm-busy="__('orders.cancel.busy')"
                                confirm-reason="required" :confirm-reason-label="__('orders.cancel.reason')" />
        @endif
    </div>
@endcan
