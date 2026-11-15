{{--
    The order panel's "Invoices" section (S11 spec §3.3), after Deliveries, on accepted / delivered orders for anyone
    who can see the order and holds client-invoices.view. Summary (order total · invoiced (n) · paid · not invoiced),
    one row per completed or pending delivery, the service lines with their invoice, and the create commands for
    admin / finance (client-invoices.manage): Create invoice per billable delivery, for a completed service-only order,
    or Invoice remaining services (D3). Invoice numbers link only when the viewer may open the invoice.
--}}
@php($user = auth()->user())
@php($billing = app(\App\Services\Documents\InvoiceBilling::class)->orderSection($order))
@php($canCreate = $user->can('create', \App\Models\ClientInvoice::class))
@php($invoiceLink = function ($invoice) use ($user) {
    $label = e($invoice->displayNumber());

    return $invoice->isVisibleTo($user)
        ? '<a href="'.e(route('crm.invoices.show', $invoice)).'" class="font-mono font-semibold text-primary hover:underline" data-invoice-ref>'.$label.'</a>'
        : '<span class="font-mono font-semibold">'.$label.'</span>';
})
<x-crm.panel-section name="invoices" :title="__('invoices.order.section')">
    <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-order-invoices>
        @if ($invoiceConflict ?? null)
            <div class="mb-3 rounded-[9px] border border-red-200 bg-bad-bg px-3 py-2 text-[13px] text-bad-fg" role="alert" data-invoice-conflict>
                {{ $invoiceConflict }}
                @if ($invoiceConflictId)<a href="{{ route('crm.invoices.show', $invoiceConflictId) }}" class="font-semibold underline">{{ __('invoices.actions.open') }}</a>@endif
            </div>
        @endif

        @if ($billing['outside_crm'])
            <p class="text-ink-soft" data-billed-outside>{{ __('invoices.order.outside_crm') }}</p>
        @else
            <dl class="mb-3 grid grid-cols-[1fr_auto] gap-x-4 gap-y-1" data-billing-summary>
                <dt class="text-ink-soft">{{ __('invoices.order.total') }}</dt>
                <dd class="text-right"><x-crm.money :amount="$billing['summary']['total']" /></dd>
                <dt class="text-ink-soft">{{ trans_choice('invoices.order.invoiced', $billing['summary']['invoiced_count'], ['count' => $billing['summary']['invoiced_count']]) }}</dt>
                <dd class="text-right"><x-crm.money :amount="$billing['summary']['invoiced']" /></dd>
                <dt class="text-ink-soft">{{ __('invoices.order.paid') }}</dt>
                <dd class="text-right"><x-crm.money :amount="$billing['summary']['paid']" /></dd>
                <dt class="font-semibold">{{ __('invoices.order.unbilled') }}</dt>
                <dd class="text-right font-semibold"><x-crm.money :amount="$billing['summary']['unbilled']" /></dd>
            </dl>

            @if ($billing['service_only'])
                @if ($billing['awaiting_completion'])
                    <p class="text-ink-soft" data-awaiting-completion>{{ __('invoices.order.service_only_wait') }}</p>
                @elseif ($billing['can_bill_service_only'] && $canCreate)
                    <x-crm.panel-action variant="primary" icon="invoices" :label="__('invoices.actions.create')" wire:click="createServicesInvoice({{ \Illuminate\Support\Js::from($order->id) }})" wire:loading.attr="disabled" data-action="create-service-invoice" />
                @elseif ($billing['can_bill_service_only'])
                    <p class="text-ink-soft">{{ __('invoices.order.none_yet') }}</p>
                @endif
            @endif

            @if ($billing['deliveries'] !== [])
                <ul class="flex flex-col gap-2" data-invoice-deliveries>
                    @foreach ($billing['deliveries'] as $row)
                        <li class="rounded-[9px] border border-line px-3 py-2" wire:key="invoice-delivery-{{ $row['delivery']->id }}" data-delivery-billing="{{ $row['state'] }}">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-mono font-semibold">{{ $row['delivery']->number }}</span>
                                <x-crm.badge :tone="$row['delivery']->status->tone()">{{ $row['delivery']->status->label() }}</x-crm.badge>
                                @if ($row['delivery']->delivered_at)<span class="text-[12px] text-ink-soft">{{ $row['delivery']->delivered_at->translatedFormat('j M') }}</span>@endif
                            </div>
                            @switch($row['state'])
                                @case('pending')
                                    <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('invoices.order.pending') }}</p>
                                    @break
                                @case('nothing_accepted')
                                    <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('invoices.order.nothing_accepted') }}</p>
                                    @break
                                @case('billed')
                                    <p class="mt-1 flex flex-wrap items-center gap-1.5 text-[12.5px]">
                                        {!! $invoiceLink($row['invoice']) !!}
                                        <x-crm.badge :tone="$row['invoice']->status->tone()">{{ $row['invoice']->status->label() }}</x-crm.badge>
                                        @if (! $row['invoice']->isDraft())
                                            <span><x-crm.money :amount="$row['invoice']->total" /> · {{ __('invoices.fields.remaining') }} <x-crm.money :amount="$row['invoice']->remaining()" :currency="false" /></span>
                                        @endif
                                    </p>
                                    @break
                                @default
                                    <p class="mt-1 text-[12.5px]">{{ trans_choice('invoices.order.accepted_lines', $row['accepted_lines'], ['count' => $row['accepted_lines']]) }} · <x-crm.money :amount="$row['amount']" /></p>
                                    @if ($canCreate)
                                        <button type="button" wire:click="createDeliveryInvoice({{ \Illuminate\Support\Js::from($row['delivery']->id) }})" wire:loading.attr="disabled" data-action="create-invoice"
                                                class="mt-2 inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-3 text-[15px] font-semibold text-white hover:bg-primary-dark min-[1100px]:min-h-9 min-[1100px]:text-[13px]">
                                            <x-crm.icon name="invoices" :size="15" /> {{ __('invoices.actions.create') }}
                                        </button>
                                    @else
                                        <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('invoices.order.none_yet') }}</p>
                                    @endif
                            @endswitch
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($billing['services'] !== [] && ! $billing['service_only'])
                <div class="mt-3" data-invoice-services>
                    <div class="mb-1 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('invoices.lines.services') }}</div>
                    <ul class="flex flex-col gap-1">
                        @foreach ($billing['services'] as $service)
                            <li class="flex flex-wrap justify-between gap-x-2" wire:key="invoice-service-row-{{ $service['item']->id }}">
                                <span class="min-w-0 break-words">{{ $service['item']->name }}</span>
                                @if ($service['invoice'])
                                    <span>{!! $invoiceLink($service['invoice']) !!}</span>
                                @else
                                    <span class="text-ink-soft">{{ __('invoices.order.service_unbilled') }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($billing['services_locked_next'])
                        <p class="mt-1.5 text-[12px] text-ink-soft" data-services-locked-next>{{ __('invoices.order.services_locked_next') }}</p>
                    @endif
                </div>
                @if ($billing['can_bill_remaining'] && $canCreate)
                    <div class="mt-3">
                        <x-crm.panel-action variant="primary" icon="invoices" :label="__('invoices.actions.remaining_services')" wire:click="createServicesInvoice({{ \Illuminate\Support\Js::from($order->id) }})" wire:loading.attr="disabled" data-action="create-remaining-invoice" />
                    </div>
                @endif
            @endif
        @endif
    </div>
</x-crm.panel-section>
