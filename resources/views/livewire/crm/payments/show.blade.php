{{--
    One payment (S11 spec §3.6). Left: alerts for its flags, Allocations (removed ones on request, ⋮ → Remove…), then
    Allocate (admin / finance, confirmed incoming UZS with a company; otherwise the card says why). Panel: commands
    (Refund money… when the company has credit, Mark reviewed when flagged), 1C data, amounts, company credit, history.
--}}
@php($user = auth()->user())
@php($manage = $this->canAllocate)
@php($money = \App\Services\Documents\OfferDocument::class)
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
@php($flag = $payment->review_flag)
@php($incoming = $payment->direction === \App\Enums\PaymentDirection::Incoming)
@php($allocations = $payment->allocations->filter(fn ($allocation) => $showRemoved || $allocation->isActive()))
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.payments') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.payments') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $payment->number }}</span>
    </nav>

    @if ($notice || session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice ?? session('status') }}</div>
    @endif
    @error('transition')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror

    <x-crm.document-page storage-key="crm-payment-panel-open">
        <x-slot:title><span class="font-mono">{{ $payment->number }}</span></x-slot:title>
        <x-slot:badges>@include('livewire.crm.payments.partials.badges', ['payment' => $payment])</x-slot:badges>
        <x-slot:total><x-crm.money :amount="$payment->amount" :currency="$payment->currency === 'UZS'" />@if ($payment->currency !== 'UZS') {{ $payment->currency }}@endif</x-slot:total>

        <x-slot:actions>
            @if ($flag === \App\Enums\PaymentReviewFlag::InvestorPayment && $user->can('investments.manage'))
                {{-- S12b spec §3.8, B13: link as a contribution, or "not an investor payment" (credit + matched now). --}}
                @php($agreementOptions = $this->linkableAgreements->map(fn ($agreement) => ['value' => $agreement->id, 'label' => $agreement->number.' · '.$agreement->badge()['label']])->values())
                @if ($agreementOptions->isEmpty())
                    <x-crm.panel-action variant="primary" icon="link" :label="__('investments_ui.payment.link')" disabled data-action="link-contribution" :hint="__('investments_ui.payment.no_agreement')" />
                @else
                    <x-crm.panel-action variant="primary" icon="link" :label="__('investments_ui.payment.link')" data-action="link-contribution"
                                        x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('investments_ui.payment.link')) }}, body: {{ \Illuminate\Support\Js::from(__('investments_ui.payment.link_body')) }}, confirm: {{ \Illuminate\Support\Js::from(__('investments_ui.payment.link')) }}, summary: {{ \Illuminate\Support\Js::from([[__('investments_ui.payout.amount'),\App\Services\Documents\OfferDocument::money($payment->amount)]]) }}, selects: [{ name: 'agreement', label: {{ \Illuminate\Support\Js::from(__('investments_ui.fields.agreement')) }}, value: {{ \Illuminate\Support\Js::from($agreementOptions->first()['value']) }}, options: {{ \Illuminate\Support\Js::from($agreementOptions) }} }], action: (input) => $wire.linkContribution(input.selects.agreement) })" />
                @endif
                <x-crm.panel-action icon="check" :label="__('investments_ui.payment.not_investor')" data-action="not-investor"
                                    wire-action="markReviewed" :confirm-title="__('investments_ui.payment.not_investor')" :confirm-body="__('investments_ui.payment.not_investor_body')"
                                    :confirm-busy="__('crm.confirm.working')" />
            @elseif ($manage && $flag && $flag !== \App\Enums\PaymentReviewFlag::UnknownCompany)
                <x-crm.panel-action variant="primary" icon="check" :label="__('payments.review.action')" data-action="mark-reviewed"
                                    wire-action="markReviewed" :confirm-title="__('payments.review.title')" :confirm-body="__('payments.review.body', ['flag' => $flag->label()])"
                                    :confirm-label="__('payments.review.action')" :confirm-busy="__('crm.confirm.working')" />
            @endif
            @if ($payment->investment_agreement_id && $payment->investmentContribution && $user->can('manageContributions', $payment->investmentAgreement))
                <x-crm.panel-action variant="danger" icon="close" :label="__('investments_ui.payment.unlink')" data-action="unlink-contribution" wire-action="unlinkContribution"
                                    :confirm-title="__('investments_ui.payment.unlink')" :confirm-body="__('investments_ui.payment.unlink_body')" confirm-reason="required"
                                    :confirm-reason-label="__('crm.confirm.reason')" :confirm-busy="__('crm.confirm.working')" />
            @endif
            @if ($payment->company && $this->credit > 0 && $user->can('create', [\App\Models\Refund::class, $payment->company]))
                <x-crm.panel-action icon="refunds" :label="__('refunds.create.action')" wire:click="openRefund({{ $payment->company_id }})" data-action="refund" />
            @endif
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="payment-1c" :title="__('payments.sections.details')">
                <dl class="{{ $dl }}">
                    <dt class="text-ink-soft">{{ __('payments.columns.payer') }}</dt>
                    <dd class="break-words">@include('livewire.crm.payments.partials.payer', ['payment' => $payment, 'link' => true])</dd>
                    <dt class="text-ink-soft">{{ __('payments.fields.direction') }}</dt>
                    <dd>{{ __('payments.direction.'.$payment->direction->value) }}</dd>
                    <dt class="text-ink-soft">{{ __('payments.columns.date') }}</dt>
                    <dd>{{ ($payment->document_date ?? $payment->paid_at)?->translatedFormat('j M Y') }}</dd>
                    <dt class="text-ink-soft">{{ __('payments.fields.purpose') }}</dt>
                    <dd class="break-words" data-purpose>{{ $payment->purpose ?: '—' }}</dd>
                    <dt class="text-ink-soft">{{ __('payments.fields.reference') }}</dt>
                    <dd class="font-mono">{{ $payment->reference ?: '—' }}</dd>
                    <dt class="text-ink-soft">1C</dt>
                    <dd class="font-mono">{{ $payment->external_1c_number ?: '—' }}</dd>
                </dl>
            </x-crm.panel-section>

            @if ($incoming)
                <x-crm.panel-section name="payment-amounts" :title="__('payments.sections.amounts')">
                    <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-amounts>
                        <dt class="text-ink-soft">{{ __('payments.fields.amount') }}</dt>
                        <dd class="text-right font-semibold"><x-crm.money :amount="$payment->amount" /></dd>
                        <dt class="text-ink-soft">{{ __('payments.fields.allocated') }}</dt>
                        <dd class="text-right"><x-crm.money :amount="(float) $payment->amount - (float) $payment->unallocated_amount" /></dd>
                        <dt class="text-ink-soft">{{ __('payments.fields.unallocated_here') }}</dt>
                        <dd class="text-right font-semibold"><x-crm.money :amount="$payment->unallocated_amount" /></dd>
                        @if ($this->credit !== null)
                            <dt class="text-ink-soft">{{ __('payments.fields.company_credit') }}</dt>
                            <dd @class(['text-right font-semibold', 'text-bad-fg' => $this->credit < 0]) data-company-credit>@if ($this->credit < 0)<span class="sr-only">{{ __('payments.negative') }}</span>−@endif<x-crm.money :amount="abs($this->credit)" /></dd>
                        @endif
                    </dl>
                </x-crm.panel-section>
            @endif

            <x-crm.panel-section name="payment-history" :title="__('crm.documents.history')">
                <x-crm.status-timeline :history="$payment->statusHistory" :statuses="\App\Enums\PaymentStatus::class" />
            </x-crm.panel-section>
        </x-slot:sections>

        {{-- Alerts per situation (spec §3.6). --}}
        {{-- S12b spec §3.8: never rendered for users without investments.view. --}}
        @if ($user->can('investments.view') && $flag === \App\Enums\PaymentReviewFlag::InvestorPayment)
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-investor-payment>
                <b>{{ __('crm.payment_flags.investor_payment') }}</b>
                <p class="mt-1">{{ preg_match('/(?<![\p{L}\p{N}])IA-/u', mb_strtoupper((string) $payment->purpose)) ? __('investments_ui.payment.why_ia') : __('investments_ui.payment.why_agreement') }} {{ __('investments_ui.payment.not_matched') }}</p>
            </div>
        @elseif ($user->can('investments.view') && $payment->investment_agreement_id)
            <div class="rounded-[11px] border border-cyan-200 bg-investment-bg px-4 py-3 text-sm text-investment" role="note" data-investment-linked>
                {{ __($incoming ? 'investments_ui.payment.linked' : 'investments_ui.payment.linked_payout', ['number' => $payment->investmentAgreement?->number]) }}
                <a href="{{ route('crm.investments.show', $payment->investment_agreement_id) }}" class="ml-1 font-semibold underline">{{ $payment->investmentAgreement?->number }}</a>
            </div>
        @endif
        @if ($payment->isUnknownPayer())
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-unknown-payer>
                <p>{{ __('payments.alerts.unknown', ['name' => $payment->payer_name ?? '—', 'tax_id' => $payment->payer_tax_id ?? '—', 'time' => $payment->payer_checked_at?->translatedFormat('j M, H:i') ?? '—']) }}</p>
                <p class="mt-1 flex flex-wrap gap-x-4">
                    @can('customers.view')<a href="{{ route('crm.customers', ['q' => $payment->payer_tax_id]) }}" class="font-semibold underline">{{ __('payments.alerts.search_stir') }}</a>@endcan
                    @can('customers.manage')<a href="{{ route('crm.clients.create', ['stir' => $payment->payer_tax_id]) }}" class="font-semibold underline">{{ __('payments.alerts.create_company') }}</a>@endcan
                </p>
            </div>
        @elseif ($flag === \App\Enums\PaymentReviewFlag::CancelledInOneC)
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="note" data-alert="cancelled">{{ __('payments.alerts.cancelled') }}</div>
        @elseif ($flag === \App\Enums\PaymentReviewFlag::AmountChanged)
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-alert="amount">{{ __('payments.alerts.amount_changed') }}</div>
        @elseif ($flag === \App\Enums\PaymentReviewFlag::PayerChanged)
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-alert="payer">{{ __('payments.alerts.payer_changed') }}</div>
        @elseif ($flag === \App\Enums\PaymentReviewFlag::OtherCompanyInvoice)
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-alert="other">{{ __('payments.alerts.other_company') }}</div>
        @elseif ($flag === \App\Enums\PaymentReviewFlag::NegativeCredit)
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="note" data-alert="negative">{{ __('payments.alerts.negative') }}</div>
        @elseif ($flag === \App\Enums\PaymentReviewFlag::ForeignCurrency)
            <div class="rounded-[11px] border border-line bg-muted-bg px-4 py-3 text-sm text-ink-soft" role="note" data-alert="foreign">{{ __('payments.alerts.foreign', ['currency' => $payment->currency]) }}</div>
        @endif
        @if (! $incoming)
            <div class="rounded-[11px] border border-line bg-white px-4 py-3 text-sm text-ink-soft" role="note" data-alert="outgoing">
                @if ($payment->refund)
                    {!! __('payments.alerts.outgoing_refund', ['number' => $user->can('view', $payment->refund) ? '<a href="'.e(route('crm.refunds.show', $payment->refund)).'" class="font-mono font-semibold text-primary underline">'.e($payment->refund->number).'</a>' : e($payment->refund->number)]) !!}
                @else
                    {{ __('payments.alerts.outgoing_unlinked') }}
                @endif
            </div>
        @endif

        <section class="overflow-hidden rounded-[14px] border border-line bg-white" data-allocations>
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('payments.allocations.title') }}</h2>
                <span class="text-ink-soft">{{ $payment->allocations->filter->isActive()->count() }}</span>
                @if ($payment->allocations->contains(fn ($allocation) => ! $allocation->isActive()))
                    <label class="ml-auto flex min-h-11 cursor-pointer items-center gap-2 text-[12.5px] sm:min-h-0"><input type="checkbox" wire:model.live="showRemoved" class="size-4"> {{ __('payments.allocations.show_removed') }}</label>
                @endif
            </div>
            @if ($allocations->isEmpty())
                <p class="px-4 py-6 text-sm text-ink-soft sm:px-4.5">{{ __('payments.allocations.none') }}</p>
            @else
                <ul class="divide-y divide-line">
                    @foreach ($allocations as $allocation)
                        @php($invoice = $allocation->allocatable)
                        <li wire:key="allocation-{{ $allocation->id }}" @class(['flex items-start gap-3 px-4 py-3 text-sm sm:px-4.5', 'text-ink-soft' => ! $allocation->isActive()])
                            @unless ($allocation->isActive()) aria-label="{{ __('invoices.payment.removed') }}" @endunless data-allocation="{{ $allocation->isActive() ? 'active' : 'removed' }}">
                            <div @class(['min-w-0 flex-1', 'line-through' => ! $allocation->isActive()])>
                                @if ($invoice instanceof \App\Models\ClientInvoice && $invoice->isVisibleTo($user))
                                    <a href="{{ route('crm.invoices.show', $invoice) }}" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline">{{ $invoice->number }}</a>
                                @else
                                    <span class="font-mono font-semibold whitespace-nowrap">{{ $invoice?->number ?? '—' }}</span>
                                @endif
                                @if ($invoice instanceof \App\Models\ClientInvoice)<x-crm.badge :tone="$invoice->status->tone()" class="ml-1 no-underline">{{ $invoice->status->label() }}</x-crm.badge>@endif
                                <span class="block text-[12.5px] text-ink-soft">{{ $allocation->created_at?->translatedFormat('j M Y, H:i') }} · {{ $allocation->source?->label() }}@if ($allocation->creator) · {{ $allocation->creator->name }}@endif</span>
                                @unless ($allocation->isActive())<span class="block text-[12.5px] no-underline">{{ __('payments.allocations.removed_by', ['name' => $allocation->remover?->name ?? '1C', 'reason' => $allocation->removed_reason]) }}</span>@endunless
                            </div>
                            <x-crm.money :amount="$allocation->amount" class="font-semibold" />
                            @if ($manage && $allocation->isActive())
                                <x-crm.row-menu :label="__('payments.allocations.menu')">
                                    <x-crm.row-menu-item danger data-action="remove-allocation"
                                                         x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('payments.remove.title', ['number' => $invoice?->number])) }}, body: {{ \Illuminate\Support\Js::from(__('payments.remove.body')) }}, confirm: {{ \Illuminate\Support\Js::from(__('payments.remove.confirm')) }}, busy: {{ \Illuminate\Support\Js::from(__('crm.confirm.working')) }}, tone: 'danger', reason: 'required', reasonLabel: {{ \Illuminate\Support\Js::from(__('crm.confirm.reason')) }}, action: (input) => $wire.removeAllocation({{ $allocation->id }}, input.reason) })">{{ __('payments.remove.action') }}</x-crm.row-menu-item>
                                </x-crm.row-menu>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @if ($manage)
            <section class="@container overflow-hidden rounded-[14px] border border-line bg-white" data-allocate>
                <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                    <div class="min-w-0">
                        <h2 class="text-[15px] font-bold">{{ __('payments.allocate.title') }}</h2>
                        @if ($payment->company)<p class="text-[12.5px] text-ink-soft">{{ $payment->company->displayName() }} · {{ __('payments.allocate.subtitle') }}</p>@endif
                    </div>
                    @if (! $this->refusal && $this->openInvoices->isNotEmpty() && $this->available > 0)
                        <button type="button" wire:click="fillOldestFirst" class="ml-auto inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-9" data-action="oldest-first">{{ __('payments.allocate.oldest_first') }}</button>
                    @endif
                </div>
                @if ($this->refusal)
                    <p class="px-4 py-6 text-sm text-ink-soft sm:px-4.5" data-allocate-refusal>{{ $this->refusal }}</p>
                @elseif ((float) $payment->unallocated_amount <= 0)
                    <p class="px-4 py-6 text-sm text-ink-soft sm:px-4.5">{{ __('payments.allocate.fully') }}</p>
                @elseif ($this->available <= 0)
                    <p class="px-4 py-6 text-sm text-ink-soft sm:px-4.5" data-allocate-held>{{ __('payments.allocate.held') }}</p>
                @elseif ($this->openInvoices->isEmpty())
                    <p class="px-4 py-6 text-sm text-ink-soft sm:px-4.5">{{ __('payments.allocate.no_open') }}</p>
                @else
                    <ul class="divide-y divide-line">
                        @foreach ($this->openInvoices as $id => $invoice)
                            <li class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3 text-sm sm:px-4.5" wire:key="open-invoice-{{ $id }}" data-open-invoice="{{ $invoice->number }}">
                                <div class="min-w-0 flex-1 basis-40">
                                    <a href="{{ route('crm.invoices.show', $invoice) }}" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline">{{ $invoice->number }}</a>
                                    <span @class(['block text-[12.5px]', 'font-semibold text-bad-fg' => $invoice->isOverdue(), 'text-ink-soft' => ! $invoice->isOverdue()])>{{ __('payments.allocate.due', ['date' => $invoice->due_date?->translatedFormat('j M Y')]) }}@if ($invoice->isOverdue()) · {{ trans_choice('invoices.due.overdue_days', $invoice->overdueDays(), ['count' => $invoice->overdueDays()]) }}@endif</span>
                                </div>
                                <span class="text-[12.5px] text-ink-soft">{{ __('invoices.fields.remaining') }} <b class="text-ink"><x-crm.money :amount="$invoice->remaining()" :currency="false" /></b></span>
                                <div class="flex w-full items-center gap-2 @md:w-auto">
                                    <input type="text" inputmode="numeric" wire:model.live.debounce.400ms="amounts.{{ $id }}" placeholder="0"
                                           aria-label="{{ __('payments.allocate.amount_label', ['number' => $invoice->number]) }}"
                                           @if (isset($this->rowErrors[$id])) aria-invalid="true" aria-describedby="allocate-error-{{ $id }}" @endif
                                           @class(['min-h-11 w-full rounded-[9px] border bg-white px-3 text-right text-base tabular-nums outline-none focus:border-primary @md:w-36 sm:min-h-9 sm:text-[13px]', 'border-red-400' => isset($this->rowErrors[$id]), 'border-line' => ! isset($this->rowErrors[$id])])>
                                    <button type="button" wire:click="fillRemaining('{{ $id }}')" class="inline-flex min-h-11 flex-none cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[12.5px] font-semibold whitespace-nowrap hover:bg-muted-bg sm:min-h-9">{{ __('payments.allocate.fill') }}</button>
                                </div>
                                @if (isset($this->rowErrors[$id]))<p id="allocate-error-{{ $id }}" class="w-full text-[12.5px] text-bad-fg">{{ $this->rowErrors[$id] }}</p>@endif
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-4 py-3 sm:px-4.5">
                        <span class="text-sm" aria-live="polite" data-allocate-total>{!! __('payments.allocate.footer', ['amount' => '<b>'.e($money::money($this->typedTotal)).'</b>', 'of' => e($money::money($this->available))]) !!}</span>
                        <button type="button" x-on:click="crmAllocatePayment($wire, $el)" @disabled($this->typedTotal <= 0)
                                class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:cursor-not-allowed disabled:opacity-60 sm:min-h-9 sm:text-[13px]" data-action="allocate">{{ __('payments.allocate.action') }}</button>
                    </div>
                @endif
            </section>
        @endif
    </x-crm.document-page>

    @include('livewire.crm.refunds.partials.create-modal')
</div>
