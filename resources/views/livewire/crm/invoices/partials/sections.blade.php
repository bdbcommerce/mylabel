{{--
    An invoice's panel sections (spec §3.2), shared by the page and the quick view ($quick: no editing, last history
    entry). Details (client, STIR, order, delivery + completion date, contract, language, manager, created, issued) ·
    Due date (draft on the page: date input ≥ today with the computed basis; else the date, basis and days overdue) ·
    Payment (paid / remaining and the allocations, removed ones struck through) · Totals · Bank details (snapshot,
    issued on) · Internal note (draft: editable) · 1C · History. The order number is a link only for viewers who may
    open the order; the delivery only for those who may open the delivery.
--}}
@php($quick = $quick ?? false)
@php($editable = ! $quick && $invoice->isDraft() && auth()->user()->can('update', $invoice))
@php($user = auth()->user())
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
@php($statusEnum = \App\Enums\ClientInvoiceStatus::class)
@php($cancelReason = $invoice->status === $statusEnum::Cancelled ? $invoice->statusHistory->last(fn ($entry) => $entry->event === null && $entry->to_status === 'cancelled')?->comment : null)
@php($projected = $invoice->isDraft() && ! $invoice->due_date_manual ? \App\Services\Documents\InvoiceBilling::dueDate($invoice->order, $invoice->company, today()) : null)
@php($basis = match (true) {
    $projected !== null => \App\Services\Documents\InvoiceBilling::basisLabel($projected['days'], $projected['basis']),
    $invoice->isDraft() => \App\Services\Documents\InvoiceBilling::basisLabel(null, 'manual'),
    default => \App\Services\Documents\InvoiceBilling::basisLabel($invoice->payment_terms_days, $invoice->payment_terms_basis),
})

@if ($cancelReason)
    <div class="mx-4 mb-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg sm:mx-4.5" data-cancel-reason>
        <b>{{ __('invoices.fields.cancel_reason') }}:</b> {{ $cancelReason }}
    </div>
@endif

<x-crm.panel-section name="invoice-details" :title="__('invoices.sections.details')">
    <dl class="{{ $dl }}">
        <dt class="text-ink-soft">{{ __('invoices.fields.client') }}</dt>
        <dd class="font-semibold break-words">
            @if ($invoice->company && $user->can('customers.view'))
                <a href="{{ route('crm.clients.show', $invoice->company) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-client-link>{{ $invoice->company->displayName() }}</a>
            @else
                {{ $invoice->company?->displayName() }}
            @endif
            @if ($invoice->company?->tax_id)<span class="block text-[12.5px] font-normal text-ink-soft">{{ __('invoices.fields.tax_id') }}: {{ $invoice->company->tax_id }}</span>@endif
        </dd>
        <dt class="text-ink-soft">{{ __('invoices.fields.order') }}</dt>
        <dd class="font-mono font-semibold" data-detail="order">
            @if ($invoice->order && $user->can('orders.view') && $invoice->order->isVisibleTo($user))
                <a href="{{ route('crm.orders.show', $invoice->order) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-order-link>{{ $invoice->order->number }}</a>
            @else
                {{ $invoice->order?->number ?? '—' }}
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('invoices.fields.basis') }}</dt>
        <dd class="break-words" data-detail="basis">
            @if ($invoice->delivery)
                @if ($user->can('deliveries.view') && $invoice->delivery->isVisibleTo($user))
                    <a href="{{ route('crm.deliveries.show', $invoice->delivery) }}" class="inline-flex min-h-11 items-center font-mono font-semibold text-primary hover:underline sm:min-h-0" data-delivery-link>{{ $invoice->delivery->number }}</a>
                @else
                    <span class="font-mono font-semibold">{{ $invoice->delivery->number }}</span>
                @endif
                @if ($invoice->delivery->delivered_at)<span class="block text-[12.5px] text-ink-soft">{{ __('invoices.fields.completed', ['date' => $invoice->delivery->delivered_at->translatedFormat('j M Y')]) }}</span>@endif
            @elseif ($invoice->serviceTicket)
                {{-- S14: a service ticket invoice names and links its ticket. --}}
                @if ($invoice->serviceTicket->isVisibleTo($user))
                    <a href="{{ route('crm.service-tickets.show', $invoice->serviceTicket) }}" class="inline-flex min-h-11 items-center font-mono font-semibold text-primary hover:underline sm:min-h-0" data-ticket-link>{{ $invoice->serviceTicket->number }}</a>
                @else
                    <span class="font-mono font-semibold">{{ $invoice->serviceTicket->number }}</span>
                @endif
                <span class="block text-[12.5px] text-ink-soft">{{ __('invoices.basis.service_ticket') }}</span>
            @else
                {{ __('invoices.basis.services') }}
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('orders.contract.label') }}</dt>
        <dd class="break-words">{{ ($invoice->salesContract ?? $invoice->order?->salesContract)?->printedLabel() ?? '—' }}</dd>
        <dt class="text-ink-soft">{{ __('orders.header.language') }}</dt>
        <dd>{{ config('crm.locale_names.'.$invoice->language, $invoice->language) }}</dd>
        <dt class="text-ink-soft">{{ __('crm.documents.manager') }}</dt>
        <dd class="break-words">{{ $invoice->manager?->name ?? '—' }}</dd>
        <dt class="text-ink-soft">{{ __('crm.documents.created') }}</dt>
        <dd>{{ $invoice->created_at?->translatedFormat('j M Y, H:i') }}@if ($invoice->creator) · {{ $invoice->creator->name }}@endif</dd>
        @if ($invoice->issued_at)
            <dt class="text-ink-soft">{{ __('invoices.fields.issued') }}</dt>
            <dd>{{ $invoice->issued_at->translatedFormat('j M Y, H:i') }}@if ($invoice->issuer) · {{ $invoice->issuer->name }}@endif</dd>
        @endif
    </dl>
</x-crm.panel-section>

<x-crm.panel-section name="invoice-due" :title="__('invoices.sections.due')" :force-open="$errors->has('dueDate')">
    <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-due-section>
        @if ($editable)
            <label for="invoice-due-date" class="mb-1 block font-semibold">{{ __('invoices.fields.due_date') }}</label>
            <input id="invoice-due-date" type="date" wire:model="dueDate" min="{{ today()->format('Y-m-d') }}"
                   x-on:keydown.enter.prevent
                   @class(['min-h-11 w-full rounded-[9px] border bg-white px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:text-[13px]', 'border-red-400' => $errors->has('dueDate'), 'border-line' => ! $errors->has('dueDate')])
                   @error('dueDate') aria-invalid="true" aria-describedby="invoice-due-date-error invoice-due-basis" @else aria-describedby="invoice-due-basis" @enderror>
            @error('dueDate')<p id="invoice-due-date-error" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
            <p id="invoice-due-basis" class="mt-1 text-[12.5px] text-ink-soft">{{ $basis }} · {{ __('invoices.due.recomputed_hint') }}</p>
        @else
            <p class="font-semibold">{{ $invoice->effectiveDueDate()?->translatedFormat('j M Y') ?? '—' }}</p>
            <p class="text-[12.5px] text-ink-soft">{{ $basis }}</p>
            @if ($invoice->isOverdue())
                <p class="mt-1 font-semibold text-bad-fg" data-overdue-days>{{ trans_choice('invoices.due.overdue_days', $invoice->overdueDays(), ['count' => $invoice->overdueDays()]) }}</p>
            @endif
        @endif
    </div>
</x-crm.panel-section>

@unless ($invoice->isDraft())
    @php($allocations = $invoice->allocations->sortBy('created_at'))
    @php($paidShare = (float) $invoice->total > 0 ? min(100, round((float) $invoice->paid_total / (float) $invoice->total * 100)) : 100)
    <x-crm.panel-section name="invoice-payment" :title="__('invoices.sections.payment')">
        <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-payment-section>
            <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1">
                <dt class="text-ink-soft">{{ __('invoices.fields.paid') }}</dt>
                <dd class="text-right font-semibold"><x-crm.money :amount="$invoice->paid_total" /></dd>
                <dt class="text-ink-soft">{{ __('invoices.fields.remaining') }}</dt>
                <dd class="text-right font-semibold"><x-crm.money :amount="$invoice->remaining()" /></dd>
            </dl>
            <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-muted-bg" aria-hidden="true"><div class="h-full bg-primary" style="width: {{ $paidShare }}%"></div></div>
            @if ($allocations->isEmpty())
                <p class="mt-2 text-ink-soft">{{ __('invoices.payment.none') }}</p>
            @endif
            {{-- Q13: credit is never applied automatically; admin / finance get a hint linking the oldest payment with money left. --}}
            @if (in_array($invoice->status, \App\Models\ClientInvoice::OPEN_STATUSES, true) && $user->can('payments.manage') && ($credit = \App\Services\Payments\CreditPosition::credit($invoice->company_id)) > 0)
                @php($creditPayment = \App\Models\Payment::query()->where('company_id', $invoice->company_id)->creditable()->where('unallocated_amount', '>', 0)->orderBy('paid_at')->first())
                @if ($creditPayment)
                    <p class="mt-2 rounded-[9px] bg-info-bg px-3 py-2 text-[12.5px] text-info-fg" data-credit-hint>
                        {{ __('invoices.payment.credit_hint', ['amount' => \App\Services\Documents\OfferDocument::money($credit), 'payment' => $creditPayment->number]) }}
                        <a href="{{ route('crm.payments.show', ['payment' => $creditPayment, 'invoice' => $invoice->id]) }}" class="font-semibold underline">{{ __('payments.allocate.title') }}</a>
                    </p>
                @endif
            @endif
            @if ($allocations->isNotEmpty())
                <ul class="mt-2 flex flex-col gap-1.5">
                    @foreach ($allocations as $allocation)
                        <li wire:key="allocation-{{ $allocation->id }}" @class(['flex flex-wrap justify-between gap-x-2', 'text-ink-soft line-through' => ! $allocation->isActive()])
                            @unless ($allocation->isActive()) aria-label="{{ __('invoices.payment.removed') }}" @endunless>
                            <span>
                                @if ($user->can('payments.view') && $allocation->payment)<a href="{{ route('crm.payments.show', $allocation->payment) }}" class="font-mono text-primary hover:underline">{{ $allocation->payment->number }}</a> · @else{{ __('invoices.payment.payment') }} · @endif
                                {{ $allocation->created_at?->translatedFormat('j M') }} · {{ $allocation->source?->label() }}@if ($allocation->creator) · {{ $allocation->creator->name }}@endif
                            </span>
                            <x-crm.money :amount="$allocation->amount" />
                            @if (! $allocation->isActive() && $allocation->removed_reason)<span class="block w-full text-[12px] no-underline">{{ $allocation->removed_reason }}</span>@endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </x-crm.panel-section>
@endunless

<x-crm.panel-section name="invoice-totals" :title="__('crm.documents.panel.totals')">
    <x-crm.document-totals :document="$invoice" :items="$invoice->items" class="px-4 pt-1 pb-4 sm:px-4.5" />
</x-crm.panel-section>

@if (! $invoice->isDraft() && is_array($invoice->bank_details))
    @php($bank = $invoice->bank_details)
    <x-crm.panel-section name="invoice-bank" :title="__('invoices.sections.bank')">
        <dl class="{{ $dl }}" data-bank-details>
            <dt class="text-ink-soft">{{ __('offer_document.bank') }}</dt>
            <dd class="break-words">{{ $bank['bank_name'] ?? '—' }}</dd>
            <dt class="text-ink-soft">{{ __('offer_document.mfo') }}</dt>
            <dd class="font-mono">{{ $bank['bank_mfo'] ?? '—' }}</dd>
            <dt class="text-ink-soft">{{ __('offer_document.account') }}</dt>
            <dd class="font-mono break-all">{{ $bank['bank_account'] ?? '—' }}</dd>
        </dl>
    </x-crm.panel-section>
@endif

<x-crm.panel-section name="invoice-notes" :title="__('invoices.sections.notes')">
    <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]">
        @if ($editable)
            <label for="invoice-notes" class="sr-only">{{ __('invoices.sections.notes') }}</label>
            <textarea id="invoice-notes" wire:model="notes" rows="3" maxlength="2000" class="w-full rounded-[9px] border border-line bg-white px-3 py-2 text-base outline-none focus:border-primary sm:text-[13px]"></textarea>
            <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('invoices.notes_hint') }}</p>
        @else
            <p class="break-words whitespace-pre-line">{{ $invoice->notes ?: '—' }}</p>
        @endif
    </div>
</x-crm.panel-section>

@unless ($invoice->isDraft())
    @include('livewire.crm.e-documents.partials.host-section', ['host' => $invoice, 'quick' => $quick])
@endunless

<x-crm.panel-section name="invoice-1c" title="1C">
    <div class="flex flex-wrap items-center gap-1.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-detail="1c">
        @if ($invoice->isDraft())
            <span class="text-ink-soft">{{ __('invoices.one_c.not_sent_draft') }}</span>
        @elseif ($invoice->needsManualOneCCancel())
            <span class="text-warn-fg">{{ __('invoices.one_c.cancel_by_hand_note') }}</span>
        @elseif ($invoice->sync_state === null)
            <span class="text-ink-soft">{{ __('invoices.one_c.not_sent') }}</span>
        @else
            <x-crm.sync-badge :state="$invoice->sync_state" :awaiting-delivery="$invoice->awaitsDeliveryInOneC()" :awaiting-order="$invoice->awaitsOrderInOneC()" :awaiting="$invoice->awaitsServicePartsInOneC() ? 'service_parts' : null" />
        @endif
        @if ($invoice->external_1c_number)<span class="font-mono">{{ $invoice->external_1c_number }}</span>@endif
        @if ($invoice->synced_at)<span class="text-[12.5px] text-ink-soft">{{ $invoice->synced_at->translatedFormat('j M Y, H:i') }}</span>@endif
    </div>
</x-crm.panel-section>

<x-crm.panel-section name="invoice-history" :title="__('crm.documents.history')">
    @if ($quick)
        <x-crm.status-timeline :history="$invoice->statusHistory->slice(-1)" :statuses="$statusEnum" />
        <a href="{{ route('crm.invoices.show', $invoice) }}" class="-mt-2 mb-3 inline-flex min-h-11 items-center px-4 text-[13px] font-semibold text-primary hover:underline sm:min-h-0 sm:px-4.5">{{ __('crm.offer_ui.full_history') }}</a>
    @else
        <x-crm.status-timeline :history="$invoice->statusHistory" :statuses="$statusEnum" />
    @endif
</x-crm.panel-section>
