{{--
    The offer's commands, shared by the full page and the list's quick view ($quick). One filled button per state;
    the customer document (Print · PDF, Open as customer) next; destructive commands last, behind a separator.
    Every confirmation is x-crm.confirm-modal; each command is re-checked on the server (OfferPanelActions).
--}}
@php($quick = $quick ?? false)
@php($statusEnum = \App\Enums\OfferStatus::class)
@php($customerAcceptance = $offer->statusHistory->first(fn ($entry) => $entry->event === null && $entry->to_status === $statusEnum::Accepted->value && $entry->source === \App\Enums\StatusChangeSource::CustomerLink))
@php($contacts = $offer->company?->contacts()->orderBy('name')->get() ?? collect())
@php($recipient = $contacts->firstWhere('id', $offer->contact_user_id) ?? $contacts->firstWhere('id', $offer->company?->default_contact_user_id) ?? $contacts->first())
@php($recipientOptions = $contacts->map(fn ($contact) => [
    'value' => $contact->id,
    'label' => $contact->name.($contact->id === $offer->company?->default_contact_user_id ? ' ★' : ''),
    'badge' => $contact->pivot->contact_role?->label(),
    'hint' => collect([$contact->pivot->position, $contact->phone ? \App\Services\Settings\CompanyDetails::formatPhone($contact->phone) : null, $contact->hasTelegram() ? 'Telegram' : null])->filter()->implode(' · '),
])->values()->all())
@php($sendDialog = [
    'title' => __('crm.offer_ui.confirm.send_title', ['number' => $offer->number]),
    'body' => __('crm.offer_ui.confirm.send_body'),
    'confirm' => __('crm.offer_ui.confirm.send_confirm'),
    'busy' => __('crm.offer_ui.confirm.send_busy'),
    'tone' => 'primary',
    'options' => $recipientOptions,
    'optionsLabel' => __('crm.offer_ui.recipient'),
    'choice' => $recipient?->id,
    'note' => $recipientOptions === [] ? __('crm.offer_ui.no_contacts').' '.__('crm.offer_ui.confirm.send_channel') : __('crm.offer_ui.confirm.send_channel'),
])
@php($templateProblem = $offer->status === $statusEnum::Draft ? \App\Services\Documents\OfferWorkflow::templateProblem($offer) : null)

@if ($customerAcceptance && $offer->order)
    <p class="rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-[13px] text-ok-fg" data-accepted-by-customer>
        {{ __('crm.offer_ui.accepted_by_customer_info', ['number' => $offer->order->number]) }}
    </p>
@endif

@include('livewire.crm.offers.partials.website-request', ['offer' => $offer])
@php($awaitsVerification = $offer->status === $statusEnum::Draft && $offer->isFromWebsite() && $offer->awaitsClientVerification())
{{-- User 2026-12-06: lines with no price (0 not typed by hand) block Send; the server refuses it too. --}}
@php($unpricedCount = $offer->status === $statusEnum::Draft ? \App\Services\Documents\UnpricedLines::count($offer->items) : 0)

@if ($templateProblem && auth()->user()->can('send', $offer))
    <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg" role="alert" data-send-blocked>
        <p id="send-blocked-{{ $quick ? 'q' : 'p' }}">{{ $templateProblem }}</p>
        <div class="mt-2 flex flex-wrap gap-x-3 gap-y-1">
            @can('update', $offer)
                <a href="{{ route('crm.offers.edit', ['offer' => $offer, 'step' => 'header']) }}" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_ui.fix_choose_template') }}</a>
            @endcan
            @if ($offer->template && auth()->user()->can('settings.manage'))
                <a href="{{ route('crm.settings.offer-templates.edit', $offer->template) }}" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_ui.fix_fill_texts', ['language' => config('crm.locale_names.'.$offer->language)]) }}</a>
            @elseif ($offer->template)
                <span>{{ __('crm.offer_ui.ask_admin', ['language' => config('crm.locale_names.'.$offer->language), 'template' => $offer->template->name]) }}</span>
            @endif
        </div>
    </div>
@endif

@can('unarchive', $offer)
    <x-crm.panel-action variant="primary" icon="restore" :label="__('crm.offers.actions.unarchive')" x-on:click="$wire.unarchive()" wire:loading.attr="disabled" />
@endcan

@can('send', $offer)
    @if ($awaitsVerification)
        {{-- A website draft of an unverified company (S4): approve its registration first; the server refuses it too. --}}
        <x-crm.panel-action variant="primary" icon="send" :label="__('crm.offer_ui.send')" data-action="send" disabled
                            aria-describedby="verify-client-{{ $offer->id }}" />
    @elseif ($unpricedCount > 0)
        <x-crm.panel-action variant="primary" icon="send" :label="__('crm.offer_ui.send')" data-action="send" disabled
                            aria-describedby="send-unpriced-{{ $quick ? 'q' : 'p' }}" />
        <p id="send-unpriced-{{ $quick ? 'q' : 'p' }}" class="-mt-1 px-1 text-[12.5px] text-ink-soft" data-send-unpriced>
            {{ \App\Services\Documents\UnpricedLines::offerMessage($unpricedCount) }}
            @can('update', $offer)
                <a href="{{ route('crm.offers.edit', $offer) }}" class="ml-1 inline-flex min-h-11 items-center font-semibold text-primary underline sm:min-h-0" data-action="fix-unpriced">{{ __('unpriced.fix_editor') }}</a>
            @endcan
        </p>
    @elseif ($templateProblem)
        {{-- Not sendable until the template has this language (reason above); the server refuses it too. --}}
        <x-crm.panel-action variant="primary" icon="send" :label="__('crm.offer_ui.send')" data-action="send" disabled
                            aria-describedby="send-blocked-{{ $quick ? 'q' : 'p' }}" />
    @else
        <x-crm.panel-action variant="primary" icon="send" :label="__('crm.offer_ui.send')" data-action="send"
                            x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from($sendDialog) }}, { action: (input) => $wire.send(input.choice ? Number(input.choice) : null) }))" />
    @endif
@endcan

@can('update', $offer)
    <x-crm.panel-action icon="edit" :label="$quick ? __('crm.offer_ui.edit_draft') : __('crm.offers.actions.edit')" :href="route('crm.offers.edit', $offer)" />
@endcan

@can('accept', $offer)
    <x-crm.panel-action variant="primary" icon="check" :label="__('crm.offer_ui.create_order')" :hint="__('crm.offer_ui.create_order_hint')" data-action="create-order"
                        wire-action="createOrder"
                        :confirm-title="__('crm.offer_ui.confirm.create_order_title', ['number' => $offer->number])"
                        :confirm-body="__('crm.offer_ui.confirm.create_order_body')"
                        :confirm-busy="__('crm.offer_ui.confirm.create_order_busy')"
                        :confirm-summary="[[__('crm.offer_ui.confirm.lines'), (string) $offer->items->count()], [__('crm.offer_ui.confirm.total'), number_format((float) $offer->total, 0, ',', ' ').' '.__('crm.documents.currency')]]" />
@endcan

{{-- S15 Q-A / D13: a tender's offer becomes an order only through the tender's Won (or the customer link). --}}
@if ($tenderInfo = \App\Services\Tenders\TenderView::forDocument($offer->id, auth()->user()))
    @if ($tenderInfo['url'])
        <x-crm.panel-action :variant="$offer->status === $statusEnum::Sent ? 'primary' : 'secondary'" icon="tenders" :label="__('tenders_ui.offer_page.open')" :href="$tenderInfo['url']" data-action="open-tender" />
    @endif
    @if ($offer->status === $statusEnum::Sent && auth()->user()->can('orders.manage'))
        <p class="-mt-1 px-1 text-[12.5px] text-ink-soft" data-tender-hint>{{ $tenderInfo['url'] ? __('tenders_ui.offer_page.hint') : __('tenders_ui.offer_page.hint_no_access', ['key' => $tenderInfo['label']]) }}</p>
    @endif
@endif

@if ($offer->order)
    @if (Route::has('crm.orders.show') && auth()->user()->can('view', $offer->order))
        <x-crm.panel-action variant="primary" icon="orders" :label="__('crm.offer_ui.open_order', ['number' => $offer->order->number])" :href="route('crm.orders.show', $offer->order)" />
    @else
        <p class="rounded-[11px] border border-line bg-canvas px-3 py-2.5 text-[13px]" data-order-placeholder>
            {{ __('crm.offer_ui.order_created_info', ['number' => $offer->order->number]) }}
        </p>
    @endif
@endif

<div class="mt-1">
    <div class="mb-1.5 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('crm.offer_ui.customer_document') }}</div>
    <div class="grid grid-cols-2 gap-2">
        <x-crm.panel-action icon="printer" :label="__('crm.offer_ui.print')" :href="route('crm.offers.print', $offer)" target="_blank" rel="noopener" data-action="print" />
        <x-crm.panel-action icon="download" :label="__('crm.offer_ui.pdf')" :href="route('crm.offers.pdf', $offer)" data-action="pdf" />
    </div>
    @if ($offer->status === $statusEnum::Sent && $offer->hasLiveLink())
        <div class="mt-2">
            <x-crm.panel-action icon="external" :label="__('crm.offer_ui.open_as_customer')" :href="$offer->publicUrl()" target="_blank" rel="noopener" data-action="open-as-customer" />
        </div>
    @endif
</div>

@if (auth()->user()->can('reject', $offer) || auth()->user()->can('delete', $offer))
    <div class="mt-1 border-t border-dashed border-line pt-3">
        @can('reject', $offer)
            <x-crm.panel-action variant="danger" icon="close" :label="__('crm.offer_ui.reject')" data-action="reject"
                                wire-action="reject"
                                :confirm-title="__('crm.offer_ui.confirm.reject_title', ['number' => $offer->number])"
                                :confirm-body="__('crm.offer_ui.confirm.reject_body')"
                                :confirm-label="__('crm.offer_ui.confirm.reject_confirm')"
                                :confirm-busy="__('crm.offer_ui.confirm.reject_busy')"
                                confirm-reason="optional" :confirm-reason-label="__('crm.offers.reject_reason')" />
        @endcan
        @can('delete', $offer)
            <x-crm.panel-action variant="danger" icon="trash" :label="__('crm.offers.actions.delete')" data-action="delete"
                                wire-action="delete"
                                :confirm-title="__('crm.offer_ui.confirm.delete_title', ['number' => $offer->number])"
                                :confirm-body="__('crm.offer_ui.confirm.delete_body')"
                                :confirm-label="__('crm.offer_ui.confirm.delete_confirm')"
                                :confirm-busy="__('crm.offer_ui.confirm.delete_busy')" />
        @endcan
    </div>
@endif
