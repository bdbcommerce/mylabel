{{--
    The order panel's sections, shared by the page and the list's quick view ($quick): Details (client card link,
    source offer, contract, price type, terms, 1C), Stock (from Accepted on), Totals and History ($quick: last event).
    Finance sees the source offer as plain text (it can't open offers).
--}}
@php($quick = $quick ?? false)
@php($statusEnum = \App\Enums\OrderStatus::class)
@php($contract = $order->salesContract)
@php($offer = $order->offer)
@php($offerUrl = $offer !== null && auth()->user()->can('view', $offer) ? route('crm.offers.show', $offer) : null)
@php($cancelReason = $order->status === $statusEnum::Cancelled ? $order->statusHistory->last(fn ($entry) => $entry->event === null && $entry->to_status === $statusEnum::Cancelled->value)?->comment : null)
{{-- S11 D1: 0 = due on the invoice date; empty = the client card's terms (or the invoice date when the card has none). --}}
@php($companyTerms = $order->company?->payment_terms_days)
@php($terms = match (true) {
    $order->payment_terms_days === 0 => __('orders.header.prepayment'),
    $order->payment_terms_days !== null => trans_choice('orders.header.days', $order->payment_terms_days, ['count' => $order->payment_terms_days]),
    ! empty($companyTerms) => __('orders.header.client_terms', ['days' => trans_choice('companies.terms.days', $companyTerms, ['count' => $companyTerms])]),
    default => __('orders.header.prepayment'),
})

<x-crm.panel-section name="details" :title="__('crm.documents.panel.details')">
    <dl class="grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]">
        <dt class="text-ink-soft">{{ __('crm.documents.client') }}</dt>
        <dd class="font-semibold break-words">
            @if ($order->company && auth()->user()->can('customers.view'))
                <a href="{{ route('crm.clients.show', $order->company) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-client-link>{{ $order->company->displayName() }}</a>
            @else
                {{ $order->company?->displayName() }}
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('crm.offer_ui.recipient') }}</dt>
        <dd class="break-words">{{ $order->contact?->name ?? '—' }}</dd>
        <dt class="text-ink-soft">{{ __('crm.documents.manager') }}</dt>
        <dd class="break-words">{{ $order->manager?->name ?? '—' }}</dd>
        <dt class="text-ink-soft">{{ __('crm.documents.created') }}</dt>
        <dd>{{ $order->created_at?->translatedFormat('j M Y, H:i') }}@if ($order->creator) · {{ $order->creator->name }}@endif</dd>
        <dt class="text-ink-soft">{{ __('orders.details.source') }}</dt>
        <dd class="break-words" data-detail="source">
            @if ($offer)
                @if ($offerUrl)
                    {!! __('orders.details.from_offer', ['number' => '<a href="'.e($offerUrl).'" class="inline-flex min-h-11 items-center font-mono font-semibold text-primary hover:underline sm:min-h-0" data-offer-link>'.e($offer->number).'</a>']) !!}
                @else
                    {!! __('orders.details.from_offer', ['number' => '<span class="font-mono font-semibold">'.e($offer->number).'</span>']) !!}
                @endif
                @if ((float) $offer->total !== (float) $order->total)
                    <span class="block text-[12.5px] text-warn-fg" data-differs-from-offer>{{ __('orders.details.differs_from_offer', ['amount' => number_format((float) $order->total - (float) $offer->total, 0, ',', ' ')]) }}</span>
                @endif
            @else
                {{ __('orders.details.direct') }}
            @endif
        </dd>
        @include('livewire.crm.tenders.partials.document-tender-row', ['info' => $order->offer_id === null ? null : \App\Services\Tenders\TenderView::forDocument($order->offer_id, auth()->user(), forOrder: true)])
        <dt class="text-ink-soft">{{ __('orders.contract.label') }}</dt>
        <dd class="break-words" data-detail="contract">
            @if ($contract)
                <span class="font-semibold">{{ $contract->printedLabel() }}</span>
                <span class="block text-[12.5px] text-ink-soft">{{ $contract->typeLabel() }}</span>
            @else
                —
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('crm.offer_ui.price_type') }}</dt>
        <dd class="flex flex-wrap items-center gap-1.5"><span>{{ $order->priceType?->name ?? '—' }}</span> <x-crm.badge tone="muted">{{ __('crm.offer_ui.internal') }}</x-crm.badge></dd>
        @if ($order->priceAgreement)
            <dt class="text-ink-soft">{{ __('crm.documents.price_source.agreement') }}</dt>
            <dd class="font-mono">{{ $order->priceAgreement->number }}</dd>
        @endif
        <dt class="text-ink-soft">{{ __('orders.header.payment_terms') }}</dt>
        <dd data-detail="payment-terms">{{ $terms }}</dd>
        {{-- The client's credit terms: checked on accept since S11 Part C (spec §3.3 "qabul qilishda tekshiriladi"). --}}
        @if ($order->company)
            <dt class="text-ink-soft">{{ __('companies.order_panel.client_terms') }}</dt>
            <dd data-client-credit-terms>
                {{ $order->company->payment_terms_days === null ? '—' : trans_choice('companies.terms.days', $order->company->payment_terms_days, ['count' => $order->company->payment_terms_days]) }}
                · {{ $order->company->credit_limit === null ? __('companies.terms.no_limit') : __('companies.order_panel.limit', ['amount' => number_format((float) $order->company->credit_limit, 0, ',', ' ').' '.__('crm.documents.currency')]) }}
                <span class="block text-[12px] text-ink-soft" data-terms-checked>{{ __('credit.terms_checked') }}</span>
            </dd>
        @endif
        <dt class="text-ink-soft">{{ __('orders.header.delivery') }}</dt>
        <dd class="break-words">{{ $order->deliveryAddress?->address ?? __('orders.header.pickup') }}</dd>
        <dt class="text-ink-soft">{{ __('orders.header.language') }}</dt>
        <dd>{{ config('crm.locale_names.'.$order->language, $order->language) }}</dd>
        <dt class="text-ink-soft">1C</dt>
        <dd class="flex flex-wrap items-center gap-1.5" data-detail="1c">
            @if ($order->status === $statusEnum::New)
                <span class="text-ink-soft">{{ __('orders.one_c.not_sent_new') }}</span>
            @else
                <x-crm.sync-badge :state="$order->sync_state" />
                @if ($order->external_1c_number)<span class="font-mono">{{ $order->external_1c_number }}</span>@endif
                @if ($order->synced_at)<span class="text-[12.5px] text-ink-soft">{{ $order->synced_at->translatedFormat('j M Y, H:i') }}</span>@endif
                @if ($order->sync_state === null && $order->external_1c_id === null)<span class="text-ink-soft">—</span>@endif
            @endif
        </dd>
        @if (filled($order->notes))
            <dt class="text-ink-soft">{{ __('crm.offer_ui.notes_internal') }}</dt>
            <dd class="break-words whitespace-pre-line">{{ $order->notes }} <x-crm.badge tone="muted">{{ __('crm.offer_ui.internal') }}</x-crm.badge></dd>
        @endif
        @if (filled($cancelReason))
            <dt class="text-ink-soft">{{ __('orders.details.cancel_reason') }}</dt>
            <dd class="break-words whitespace-pre-line" data-detail="cancel-reason">{{ $cancelReason }}</dd>
        @endif
    </dl>
</x-crm.panel-section>

@if ($order->status !== $statusEnum::New)
    @php($reservations = $order->items->flatMap(fn ($item) => $item->reservations))
    @php($goods = $order->items->filter(fn ($item) => $item->product !== null && $item->product->kind !== \App\Enums\ProductKind::Service))
    <x-crm.panel-section name="stock" :title="__('orders.stock.title')">
        <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-stock-section>
            <dt class="text-ink-soft">{{ __('orders.stock.warehouse') }}</dt>
            <dd class="text-right font-mono">{{ $reservations->first()?->warehouse?->code ?? '—' }}</dd>
            <dt class="text-ink-soft">{{ __('orders.stock.reserved_lines') }}</dt>
            <dd class="text-right font-semibold">{{ $goods->count() }}</dd>
            <dt class="text-ink-soft">{{ __('orders.stock.short_lines') }}</dt>
            <dd @class(['text-right font-semibold', 'text-warn-fg' => $order->status === $statusEnum::Accepted && $order->items->where('is_backorder', true)->isNotEmpty()])>{{ $order->items->where('is_backorder', true)->count() }}</dd>
            <dt class="text-ink-soft">{{ __('orders.stock.services') }}</dt>
            <dd class="text-right">{{ $order->items->count() - $goods->count() }}</dd>
            <dt class="text-ink-soft">{{ __('orders.stock.reservations') }}</dt>
            <dd class="text-right">
                @foreach ($reservations->groupBy(fn ($reservation) => $reservation->status->value) as $state => $group)
                    <x-crm.badge :tone="$group->first()->status->tone()" wire:key="reservation-state-{{ $state }}">{{ $group->first()->status->label() }}: {{ $group->count() }}</x-crm.badge>
                @endforeach
                @if ($reservations->isEmpty()) — @endif
            </dd>
        </dl>
    </x-crm.panel-section>
@endif

@if (in_array($order->status, [$statusEnum::Accepted, $statusEnum::Delivered], true) && ! $order->isServiceOnly())
    @include('livewire.crm.orders.partials.deliveries', ['order' => $order])
@endif

{{-- S11: billing of the order's deliveries and services. --}}
@if (in_array($order->status, [$statusEnum::Accepted, $statusEnum::Delivered], true) && auth()->user()->can('client-invoices.view'))
    @include('livewire.crm.orders.partials.invoices', ['order' => $order])
@endif

{{-- S13b review §8: each current e-document of the order's deliveries and invoices (status only, no money). --}}
@if ($order->status !== $statusEnum::New && ($eSummary = \App\Services\EDocuments\EDocumentDisplay::orderSummary($order)))
    <x-crm.panel-section name="order-e-documents" :title="__('e_documents.sections.panel')">
        <ul class="flex flex-col gap-1.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-order-e-documents>
            @foreach ($eSummary['items'] as $item)
                <li class="flex flex-wrap items-center gap-1.5" wire:key="order-edoc-{{ $item['document']->id }}">
                    <span class="font-mono font-semibold">{{ $item['host'] }}</span>
                    <x-crm.badge :tone="\App\Services\EDocuments\EDocumentDisplay::tone($item['document'])">{{ \App\Services\EDocuments\EDocumentDisplay::badgeText($item['document']) }}</x-crm.badge>
                </li>
            @endforeach
        </ul>
        <p class="-mt-2 px-4 pb-4 text-[12.5px] text-ink-soft sm:px-4.5">{{ __('e_documents.order.found_hint') }}</p>
    </x-crm.panel-section>
@endif

<x-crm.panel-section name="totals" :title="__('crm.documents.panel.totals')">
    <x-crm.document-totals :document="$order" :items="$order->items" class="px-4 pt-1 pb-4 sm:px-4.5" />
</x-crm.panel-section>

@include('livewire.crm.tasks.partials.mount', ['record' => $order])

<x-crm.panel-section name="history" :title="__('crm.documents.history')">
    @php($createdFrom = $offer ? ['number' => $offer->number, 'url' => $offerUrl] : null)
    @if ($quick)
        <x-crm.status-timeline :history="$order->statusHistory->slice(-1)" :statuses="$statusEnum" :created-from="$createdFrom" />
        <a href="{{ route('crm.orders.show', $order) }}" class="-mt-2 mb-3 inline-flex min-h-11 items-center px-4 text-[13px] font-semibold text-primary hover:underline sm:min-h-0 sm:px-4.5">{{ __('crm.offer_ui.full_history') }}</a>
    @else
        <x-crm.status-timeline :history="$order->statusHistory" :statuses="$statusEnum" :created-from="$createdFrom" />
    @endif
</x-crm.panel-section>
