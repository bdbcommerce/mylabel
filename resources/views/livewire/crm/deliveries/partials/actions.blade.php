{{--
    A delivery's commands (spec §3.3), shared by the page and the list's quick view ($quick). Pending, manager:
    Complete delivery (primary) · Edit · Assign courier… · Delivery note Print / PDF · Cancel delivery… (danger, reason
    required). Pending, assigned courier: Complete · PDF. Completed / cancelled: Print / PDF only (courier: PDF, not
    for cancelled). Commands a role can't take are not rendered. Each is re-checked on the server.
--}}
@php($quick = $quick ?? false)
@php($user = auth()->user())
@php($isCourier = ! $user->can('deliveries.manage'))

@can('complete', $delivery)
    <x-crm.panel-action variant="primary" icon="check" :label="__('deliveries.ui.actions.complete')" :href="route('crm.deliveries.complete', $delivery)" data-action="complete" />
@endcan

{{-- S11 spec §3.3: on the delivery screens only admin creates the invoice (finance has no delivery screens). --}}
@if (! $isCourier && $delivery->hasAcceptedGoods() && $delivery->activeInvoice === null && $user->can('create', \App\Models\ClientInvoice::class) && $delivery->order && in_array($delivery->order->status, [\App\Enums\OrderStatus::Accepted, \App\Enums\OrderStatus::Delivered], true))
    <x-crm.panel-action variant="primary" icon="invoices" :label="__('invoices.actions.create')" wire:click="createDeliveryInvoice({{ \Illuminate\Support\Js::from($delivery->id) }})" wire:loading.attr="disabled" data-action="create-invoice" />
@endif

@can('update', $delivery)
    <x-crm.panel-action icon="edit" :label="__('deliveries.ui.actions.edit')" :href="route('crm.deliveries.edit', $delivery)" data-action="edit" />
@endcan

@can('assign', $delivery)
    @php($courierOptions = \App\Livewire\Crm\Deliveries\Concerns\DeliveryPanelActions::courierOptions($delivery)->prepend(['value' => '', 'label' => __('deliveries.ui.assign.later')])->values()->all())
    <x-crm.panel-action icon="customers" :label="__('deliveries.ui.actions.assign')" data-action="assign"
                        x-on:click="$store.confirm.ask({
                            title: {{ \Illuminate\Support\Js::from(__('deliveries.ui.assign.title', ['number' => $delivery->number])) }},
                            body: {{ \Illuminate\Support\Js::from(__('deliveries.ui.assign.body')) }},
                            confirm: {{ \Illuminate\Support\Js::from(__('deliveries.ui.assign.confirm')) }},
                            busy: {{ \Illuminate\Support\Js::from(__('crm.confirm.working')) }},
                            tone: 'primary',
                            selects: [{ name: 'courier', label: {{ \Illuminate\Support\Js::from(__('deliveries.ui.fields.courier')) }}, value: {{ \Illuminate\Support\Js::from((string) ($delivery->assigned_user_id ?? '')) }}, options: {{ \Illuminate\Support\Js::from($courierOptions) }} }],
                            action: (input) => $wire.assignCourier(input.selects.courier ?? ''),
                        })" />
@endcan

@can('print', $delivery)
    <div class="mt-1">
        <div class="mb-1.5 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('deliveries.note.title') }}</div>
        <div @class(['grid gap-2', 'grid-cols-2' => ! $isCourier])>
            @unless ($isCourier)
                <x-crm.panel-action icon="printer" :label="__('crm.offer_ui.print')" :href="route('crm.deliveries.print', $delivery)" target="_blank" rel="noopener" data-action="print" />
            @endunless
            <x-crm.panel-action icon="download" :label="__('crm.offer_ui.pdf')" :href="route('crm.deliveries.pdf', $delivery)" data-action="pdf" data-guard-skip />
        </div>
    </div>
@endcan

@can('cancel', $delivery)
    <div class="mt-1 border-t border-dashed border-line pt-3">
        <x-crm.panel-action variant="danger" icon="close" :label="__('deliveries.ui.actions.cancel')" data-action="cancel"
                            wire-action="cancelDelivery"
                            :confirm-title="__('deliveries.ui.cancel.title', ['number' => $delivery->number])"
                            :confirm-body="__('deliveries.ui.cancel.body')"
                            :confirm-label="__('deliveries.ui.actions.cancel_confirm')"
                            :confirm-busy="__('crm.confirm.working')"
                            confirm-reason="required" :confirm-reason-label="__('deliveries.ui.cancel.reason')" />
    </div>
@endcan
