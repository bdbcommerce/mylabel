<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.offers') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.offers') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $offer->number }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif
    @error('transition')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror

    <x-crm.document-page>
        <x-slot:title><span class="font-mono">{{ $offer->number }}</span></x-slot:title>

        <x-slot:badges>
            <x-crm.badge :tone="$offer->status->tone()">{{ $offer->status->label() }}</x-crm.badge>
            @if ($offer->isOverdue())
                <x-crm.badge tone="warn">{{ __('crm.offers.overdue') }}</x-crm.badge>
            @endif
            @if ($offer->isArchived())
                <x-crm.badge tone="muted">{{ __('crm.offers.archived') }}</x-crm.badge>
            @endif
            @if ($offerTender = \App\Services\Tenders\TenderView::forDocument($offer->id, auth()->user()))
                <x-crm.badge tone="violet" data-tender-flag>{{ __('tenders_ui.flags.tender') }}</x-crm.badge>
                @if ($offerTender['openable'] && in_array($offerTender['tender']->status, [\App\Enums\TenderStatus::Lost, \App\Enums\TenderStatus::Cancelled], true))
                    <x-crm.badge tone="muted">{{ __($offerTender['tender']->status === \App\Enums\TenderStatus::Lost ? 'tenders_ui.flags.tender_lost' : 'tenders_ui.flags.tender_cancelled') }}</x-crm.badge>
                @endif
            @endif
            <x-crm.sync-badge :state="$offer->sync_state" :awaiting-client="$offer->isFromWebsite() && $offer->awaitsClientVerification()" :awaiting-company="$offer->awaitsCompanyInOneC()" />
        </x-slot:badges>
        <x-slot:barExtra><x-crm.tasks-count :record="$offer" /></x-slot:barExtra>

        <x-slot:total><x-crm.money :amount="$offer->total" /></x-slot:total>

        {{-- Only the actions the user may take right now; each is re-checked on the server. --}}
        <x-slot:actions>
            @include('livewire.crm.offers.partials.actions', ['offer' => $offer, 'quick' => false])
            @include('livewire.crm.tasks.partials.add-action')
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.offers.partials.sections', ['offer' => $offer, 'quick' => false])
        </x-slot:sections>

        @if ($offer->isArchived())
            <div class="rounded-[11px] border border-line bg-white px-4 py-3 text-sm text-ink-soft">
                {{ __('crm.offers.archived_hint', ['date' => \App\Services\Documents\OfferDocument::sentenceDate($offer->archived_at), 'days' => $archiveDays, 'delete' => $deleteDays]) }}
            </div>
        @elseif ($offer->isOverdue())
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg">{{ __('crm.offers.overdue_hint') }}</div>
        @elseif ($offer->status === \App\Enums\OfferStatus::Sent)
            <div class="rounded-[11px] border border-line bg-white px-4 py-3 text-sm text-ink-soft">{{ __('crm.offers.locked_hint') }}</div>
        @endif

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="border-b border-line px-4 py-4 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.documents.lines') }}</h2></div>
            <x-crm.document-lines :document="$offer" :items="$offer->items" :totals="false" />
        </section>
    </x-crm.document-page>
</div>
