{{--
    A delivery's panel sections (spec §3.3), shared by the page and the quick view ($quick: last event only).
    Details · Address and contact (map, call) · Courier instructions · Internal note (staff) · Handover (completed:
    who, when, recipient, reason, the "damaged" 1C write-off hint for staff, photos) · 1C (staff) · History (staff).
    Courier ($courier): order number and client as plain text, no warehouse/creator, no internal note, history, 1C or
    cancel reason. No money anywhere.
--}}
@php($quick = $quick ?? false)
@php($courier = $courier ?? false)
@php($statusEnum = \App\Enums\DeliveryStatus::class)
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
@php($cancelReason = ! $courier && $delivery->status === $statusEnum::Cancelled ? $delivery->statusHistory->last(fn ($entry) => $entry->event === null && $entry->to_status === 'cancelled')?->comment : null)
@php($photos = $delivery->attachments->where('kind', \App\Enums\AttachmentKind::SignedDeliveryNote)->filter(fn ($photo) => auth()->user()->can('viewPhoto', [$delivery, $photo]))->values())

@if ($cancelReason)
    <div class="mx-4 mb-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg sm:mx-4.5" data-cancel-reason>
        <b>{{ __('deliveries.ui.cancelled_reason') }}</b> {{ $cancelReason }} {{ __('deliveries.ui.cancelled_back_to_order') }}
    </div>
@endif

@if (($invoiceConflict ?? null) && ! $courier)
    <div class="mx-4 mb-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg sm:mx-4.5" role="alert" data-invoice-conflict>
        {{ $invoiceConflict }}
        @if ($invoiceConflictId)<a href="{{ route('crm.invoices.show', $invoiceConflictId) }}" class="font-semibold underline">{{ __('invoices.actions.open') }}</a>@endif
    </div>
@endif

<x-crm.panel-section name="delivery-details" :title="__('crm.documents.panel.details')">
    <dl class="{{ $dl }}">
        <dt class="text-ink-soft">{{ __('deliveries.ui.fields.order') }}</dt>
        <dd class="font-mono font-semibold">
            @if (! $courier && $delivery->order && auth()->user()->can('view', $delivery->order))
                <a href="{{ route('crm.orders.show', $delivery->order) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-order-link>{{ $delivery->order->number }}</a>
            @else
                {{ $delivery->order?->number }}
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('crm.documents.client') }}</dt>
        <dd class="font-semibold break-words">
            @if (! $courier && $delivery->company && auth()->user()->can('customers.view'))
                <a href="{{ route('crm.clients.show', $delivery->company) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0">{{ $delivery->company->displayName() }}</a>
            @else
                {{ $delivery->company?->displayName() }}
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('deliveries.ui.fields.method') }}</dt>
        <dd>
            {{ $delivery->method->label() }}
            @if ($delivery->carrier_name || $delivery->tracking_no)
                <span class="block text-ink-soft" data-carrier>{{ collect([$delivery->carrier_name, $delivery->tracking_no])->filter()->implode(' · ') }}</span>
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('deliveries.ui.fields.planned') }}</dt>
        <dd>{{ $delivery->planned_at?->translatedFormat('j M Y') ?? '—' }}</dd>
        @if ($delivery->method !== \App\Enums\DeliveryMethod::Pickup)
            <dt class="text-ink-soft">{{ __('deliveries.ui.fields.courier') }}</dt>
            <dd>
                {{ $delivery->courier?->name ?? __('deliveries.ui.no_courier') }}
                @if (! $courier && $delivery->status === $statusEnum::Pending && $delivery->courierLacksAccess())
                    <span class="mt-1 block text-[12.5px] text-warn-fg">{{ __('deliveries.ui.courier_no_access_hint') }}</span>
                @endif
            </dd>
        @endif
        @unless ($courier)
            <dt class="text-ink-soft">{{ __('deliveries.ui.fields.warehouse') }}</dt>
            <dd>{{ $delivery->warehouse ? $delivery->warehouse->code.' · '.$delivery->warehouse->name : '—' }}</dd>
            <dt class="text-ink-soft">{{ __('crm.documents.created') }}</dt>
            <dd>{{ $delivery->created_at?->translatedFormat('j M Y, H:i') }}@if ($delivery->creator) · {{ $delivery->creator->name }}@endif</dd>
        @endunless
    </dl>
</x-crm.panel-section>

@if ($delivery->method !== \App\Enums\DeliveryMethod::Pickup)
    <x-crm.panel-section name="delivery-address" :title="__('deliveries.ui.sections.address')">
        <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]">
            <p class="break-words" data-address>{{ $delivery->address_text ?? '—' }}</p>
            @if ($delivery->address_region)<p class="text-ink-soft">{{ \App\Enums\UzRegion::tryFrom($delivery->address_region)?->label() ?? $delivery->address_region }}</p>@endif
            @if ($delivery->contact_name)<p class="mt-2 font-semibold">{{ $delivery->contact_name }}</p>@endif
            <div class="mt-2 flex flex-wrap gap-2">@include('livewire.crm.deliveries.partials.contact-links', ['delivery' => $delivery])</div>
            @unless ($courier)<p class="mt-2 text-[12.5px] text-ink-soft">{{ __('deliveries.ui.address_snapshot_hint') }}</p>@endunless
        </div>
    </x-crm.panel-section>
@endif

<x-crm.panel-section name="delivery-instructions" :title="__('deliveries.ui.fields.instructions')">
    <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]">
        <p class="break-words whitespace-pre-line" data-instructions>{{ $delivery->courier_instructions ?: '—' }}</p>
        @unless ($courier)<p class="mt-1 text-[12.5px] text-ink-soft">{{ __('deliveries.ui.instructions_hint') }}</p>@endunless
    </div>
</x-crm.panel-section>

@unless ($courier)
    <x-crm.panel-section name="delivery-notes" :title="__('deliveries.ui.fields.notes')">
        <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-internal-note>
            <p class="break-words whitespace-pre-line">{{ $delivery->notes ?: '—' }}</p>
            @if ($delivery->notes)<p class="mt-1 text-[12.5px] text-ink-soft">{{ __('deliveries.ui.notes_hint') }}</p>@endif
        </div>
    </x-crm.panel-section>
@endunless

@if ($delivery->isCompleted())
    <x-crm.panel-section name="delivery-handover" :title="__('deliveries.ui.sections.handover')">
        <dl class="{{ $dl }}" data-handover>
            <dt class="text-ink-soft">{{ __('deliveries.ui.fields.completed') }}</dt>
            <dd>{{ $delivery->delivered_at?->translatedFormat('j M Y, H:i') }}@if ($delivery->completer) · {{ $delivery->completer->name }}@endif</dd>
            <dt class="text-ink-soft">{{ __('deliveries.ui.fields.recipient') }}</dt>
            <dd class="break-words">{{ $delivery->recipient_name }}</dd>
            @if ($delivery->power_of_attorney_no)
                <dt class="text-ink-soft">{{ __('deliveries.ui.fields.power_of_attorney') }}</dt>
                <dd>{{ $delivery->power_of_attorney_no }}</dd>
            @endif
            @if ($delivery->partial_reason_code)
                <dt class="text-ink-soft">{{ __('deliveries.ui.fields.reason') }}</dt>
                <dd class="break-words">{{ $delivery->partial_reason_code->label() }}@if ($delivery->partial_reason_text): {{ $delivery->partial_reason_text }}@endif</dd>
            @endif
        </dl>
        @if (! $courier && $delivery->partial_reason_code === \App\Enums\DeliveryShortReason::Damaged)
            <p class="mx-4 mb-3 rounded-[9px] border border-amber-200 bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg sm:mx-4.5" data-damaged-hint>{{ __('deliveries.warnings.damaged_hint') }}</p>
        @endif
        @if ($photos->isNotEmpty())
            <div class="flex flex-wrap gap-2 px-4 pb-4 sm:px-4.5" data-photos>
                @foreach ($photos as $index => $photo)
                    <a href="{{ route('crm.deliveries.photos.show', [$delivery, $photo->id]) }}" target="_blank" rel="noopener" wire:key="photo-{{ $photo->id }}"
                       class="inline-flex min-h-11 items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold text-primary hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
                        <x-crm.icon name="image" :size="15" /> {{ __('deliveries.ui.photo_n', ['n' => $index + 1]) }}
                    </a>
                @endforeach
            </div>
        @endif
    </x-crm.panel-section>
@endif

{{-- S11 spec §3.3: the invoice that bills this delivery (number + status only: delivery screens show no money). --}}
@if (! $courier && $delivery->isCompleted() && auth()->user()->can('client-invoices.view'))
    @php($deliveryInvoice = $delivery->activeInvoice)
    <x-crm.panel-section name="delivery-invoice" :title="__('invoices.delivery.section')">
        <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-delivery-invoice>
            @if (! $delivery->hasAcceptedGoods())
                <p class="text-ink-soft">{{ __('invoices.order.nothing_accepted') }}</p>
            @elseif ($deliveryInvoice === null)
                <p class="text-ink-soft">{{ __('invoices.delivery.none') }}</p>
            @else
                <p class="flex flex-wrap items-center gap-1.5">
                    @if ($deliveryInvoice->isVisibleTo(auth()->user()))
                        <a href="{{ route('crm.invoices.show', $deliveryInvoice) }}" class="font-mono font-semibold text-primary hover:underline">{{ $deliveryInvoice->displayNumber() }}</a>
                    @else
                        <span class="font-mono font-semibold">{{ $deliveryInvoice->displayNumber() }}</span>
                    @endif
                    <x-crm.badge :tone="$deliveryInvoice->status->tone()">{{ $deliveryInvoice->status->label() }}</x-crm.badge>
                </p>
            @endif
        </div>
    </x-crm.panel-section>
@endif

@include('livewire.crm.tasks.partials.mount', ['record' => $delivery])

@unless ($courier)
    {{-- S13b: e-documents found for the delivery (never money here); a refused delivery with one gets a warning. --}}
    @if ($delivery->isCompleted() && ! $delivery->hasAcceptedGoods() && ($refusedEDoc = \App\Services\EDocuments\EDocumentDisplay::current($delivery)->first(fn ($document) => $document->status !== \App\Enums\EDocumentStatus::Rejected)))
        <div class="mx-4 mb-3 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg sm:mx-4.5" role="note" data-refused-e-document>
            {{ __('e_documents.refused_warning', ['type' => $refusedEDoc->type->label(), 'number' => $refusedEDoc->number]) }}
        </div>
    @endif
    @if ($delivery->isCompleted())
        @include('livewire.crm.e-documents.partials.host-section', ['host' => $delivery, 'quick' => $quick])
    @endif

    <x-crm.panel-section name="delivery-1c" title="1C">
        <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-one-c-section>
            @if (! $delivery->isCompleted())
                <p class="text-ink-soft">{{ __('deliveries.ui.one_c_after_completion') }}</p>
            @elseif ($delivery->sync_state === null)
                <x-crm.badge tone="muted">{{ __('deliveries.ui.sync_not_sent') }}</x-crm.badge>
            @else
                <x-crm.sync-badge :state="$delivery->sync_state" :awaiting-order="$delivery->awaitsOrderInOneC()" />
                @if ($delivery->external_1c_number)<p class="mt-1.5 font-mono">{{ $delivery->external_1c_number }}</p>@endif
            @endif
        </div>
    </x-crm.panel-section>

    <x-crm.panel-section name="delivery-history" :title="__('crm.documents.history')">
        @if ($quick)
            <x-crm.status-timeline :history="$delivery->statusHistory->slice(-1)" :statuses="$statusEnum" />
            <a href="{{ route('crm.deliveries.show', $delivery) }}" class="-mt-2 mb-3 inline-flex min-h-11 items-center px-4 text-[13px] font-semibold text-primary hover:underline sm:min-h-0 sm:px-4.5">{{ __('crm.offer_ui.full_history') }}</a>
        @else
            <x-crm.status-timeline :history="$delivery->statusHistory" :statuses="$statusEnum" />
        @endif
    </x-crm.panel-section>
@endunless
