{{--
    The offer panel's sections, shared by the full page and the list's quick view ($quick): Customer link (state pill
    in its heading), Details (incl. language / template / price type), Totals, History ($quick: last event only).
--}}
@php($quick = $quick ?? false)
@php($statusEnum = \App\Enums\OfferStatus::class)
@php($milestones = $offer->statusHistory->filter(fn ($entry) => $entry->event === null && $entry->from_status !== null))
@php($rejectReason = $offer->status === $statusEnum::Rejected ? $offer->statusHistory->last(fn ($entry) => $entry->event === null && $entry->to_status === $statusEnum::Rejected->value)?->comment : null)
@php($cardPriceType = $offer->company?->price_type_id)

@include('livewire.crm.offers.partials.link-section', ['offer' => $offer, 'quick' => $quick])

<x-crm.panel-section name="details" :title="__('crm.documents.panel.details')">
    <dl class="grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]">
        <dt class="text-ink-soft">{{ __('crm.documents.client') }}</dt>
        <dd class="font-semibold break-words">{{ $offer->company?->displayName() }}</dd>
        @include('livewire.crm.tenders.partials.document-tender-row', ['info' => \App\Services\Tenders\TenderView::forDocument($offer->id, auth()->user())])
        <dt class="text-ink-soft">{{ __('crm.documents.contact') }}</dt>
        <dd class="break-words">{{ $offer->contact?->name ?? '—' }}</dd>
        <dt class="text-ink-soft">{{ __('crm.documents.manager') }}</dt>
        <dd class="break-words">{{ $offer->manager?->name ?? '—' }}</dd>
        <dt class="text-ink-soft">{{ __('crm.documents.author') }}</dt>
        <dd class="break-words">{{ $offer->creator?->name ?? '—' }}</dd>
        @include('livewire.crm.offers.partials.website-details', ['offer' => $offer])
        <dt class="text-ink-soft">{{ __('crm.offer_ui.language') }}</dt>
        <dd data-detail="language">{{ config('crm.locale_names.'.$offer->language, $offer->language) }}</dd>
        <dt class="text-ink-soft">{{ __('crm.offer_ui.template') }}</dt>
        <dd class="break-words" data-detail="template">{{ $offer->template?->name ?? '—' }}</dd>
        <dt class="text-ink-soft">{{ __('crm.offer_ui.price_type') }}</dt>
        <dd class="flex flex-wrap items-center gap-1.5" data-detail="price-type">
            <span>{{ $offer->priceType?->name ?? '—' }}</span>
            <x-crm.badge tone="muted">{{ __('crm.offer_ui.internal') }}</x-crm.badge>
            @if ($offer->price_type_id !== null && $offer->price_type_id === $cardPriceType)
                <span class="text-[12px] text-ink-soft">{{ __('crm.offer_ui.price_type_from_card') }}</span>
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('crm.documents.created') }}</dt>
        <dd>{{ $offer->created_at?->translatedFormat('j M Y, H:i') }}</dd>
        <dt class="text-ink-soft">{{ __('crm.offers.valid_until') }}</dt>
        <dd>{{ $offer->valid_until?->translatedFormat('j M Y') ?? '—' }}</dd>
        @foreach ($milestones as $entry)
            @php($milestone = $statusEnum::tryFrom($entry->to_status))
            <dt class="text-ink-soft" wire:key="milestone-label-{{ $entry->id }}">{{ $milestone?->label() ?? $entry->to_status }}</dt>
            <dd wire:key="milestone-{{ $entry->id }}">{{ $entry->created_at?->translatedFormat('j M Y, H:i') }}</dd>
        @endforeach
        <dt class="text-ink-soft">{{ __('crm.documents.panel.updated') }}</dt>
        <dd>{{ $offer->updated_at?->translatedFormat('j M Y, H:i') }}</dd>
        @if ($offer->priceAgreement)
            <dt class="text-ink-soft">{{ __('crm.documents.price_source.agreement') }}</dt>
            <dd class="font-mono">{{ $offer->priceAgreement->number }}</dd>
        @endif
        @if ($offer->order)
            <dt class="text-ink-soft">{{ __('crm.offers.resulting_order') }}</dt>
            <dd class="flex flex-wrap items-center gap-2">
                @if (Route::has('crm.orders.show') && auth()->user()->can('view', $offer->order))
                    <a href="{{ route('crm.orders.show', $offer->order) }}" class="font-mono font-semibold text-primary hover:underline">{{ $offer->order->number }}</a>
                @else
                    <span class="font-mono font-semibold">{{ $offer->order->number }}</span>
                @endif
                <x-crm.badge :tone="$offer->order->status->tone()">{{ $offer->order->status->label() }}</x-crm.badge>
            </dd>
        @endif
        @if (filled($offer->notes))
            <dt class="text-ink-soft">{{ __('crm.offer_ui.notes_internal') }}</dt>
            <dd class="break-words whitespace-pre-line">{{ $offer->notes }} <x-crm.badge tone="muted">{{ __('crm.offer_ui.internal') }}</x-crm.badge></dd>
        @endif
        @if (filled($rejectReason))
            <dt class="text-ink-soft">{{ __('crm.documents.panel.reject_reason') }}</dt>
            <dd class="break-words whitespace-pre-line">{{ $rejectReason }}</dd>
        @endif
    </dl>
</x-crm.panel-section>

<x-crm.panel-section name="totals" :title="__('crm.documents.panel.totals')">
    <x-crm.document-totals :document="$offer" :items="$offer->items" class="px-4 pt-1 pb-4 sm:px-4.5" />
</x-crm.panel-section>

@include('livewire.crm.tasks.partials.mount', ['record' => $offer])

<x-crm.panel-section name="history" :title="__('crm.documents.history')">
    @if ($quick)
        <x-crm.status-timeline :history="$offer->statusHistory->slice(-1)" :statuses="$statusEnum" />
        <a href="{{ route('crm.offers.show', $offer) }}" class="-mt-2 mb-3 inline-flex min-h-11 items-center px-4 text-[13px] font-semibold text-primary hover:underline sm:min-h-0 sm:px-4.5">{{ __('crm.offer_ui.full_history') }}</a>
    @else
        <x-crm.status-timeline :history="$offer->statusHistory" :statuses="$statusEnum" />
    @endif
</x-crm.panel-section>
