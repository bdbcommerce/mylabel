{{-- One refund (S11 spec §3.9). --}}
@php($snapshot = (array) $refund->bank_account_snapshot)
@php($status = \App\Enums\RefundStatus::class)
@php($paidAfterCancel = $refund->status === $status::Paid && $refund->statusHistory->contains(fn ($entry) => ($entry->meta['paid_after_cancel'] ?? false)))
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.refunds') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.refunds') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $refund->number }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif
    @error('transition')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror

    <x-crm.document-page storage-key="crm-refund-panel-open">
        <x-slot:title><span class="font-mono">{{ $refund->number }}</span></x-slot:title>
        <x-slot:badges>@include('livewire.crm.refunds.partials.badges', ['refund' => $refund])</x-slot:badges>
        <x-slot:total><x-crm.money :amount="$refund->amount" /></x-slot:total>

        <x-slot:actions>
            @can('cancel', $refund)
                <x-crm.panel-action variant="danger" icon="close" :label="__('refunds.cancel.action')" data-action="cancel-refund"
                                    wire-action="cancelRefund" :confirm-title="__('refunds.cancel.title', ['number' => $refund->number])"
                                    :confirm-body="__('refunds.cancel.body')" :confirm-note="filled($refund->external_1c_id) ? __('invoices.one_c.cancel_by_hand_note') : null"
                                    :confirm-label="__('refunds.cancel.confirm')" :confirm-busy="__('crm.confirm.working')"
                                    confirm-reason="required" :confirm-reason-label="__('crm.confirm.reason')" />
            @endcan
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="refund-details" :title="__('invoices.sections.details')">
                <dl class="{{ $dl }}">
                    <dt class="text-ink-soft">{{ __('invoices.fields.client') }}</dt>
                    <dd class="break-words">@if ($refund->company && auth()->user()->can('customers.view'))<a href="{{ route('crm.clients.show', ['company' => $refund->company, 'tab' => 'finance']) }}" class="text-primary hover:underline">{{ $refund->company->displayName() }}</a>@else{{ $refund->company?->displayName() }}@endif</dd>
                    <dt class="text-ink-soft">{{ __('refunds.fields.reason') }}</dt>
                    <dd class="break-words">{{ $refund->reason_code?->label() }}@if ($refund->reason_text) — {{ $refund->reason_text }}@endif</dd>
                    <dt class="text-ink-soft">{{ __('crm.documents.created') }}</dt>
                    <dd>{{ $refund->created_at?->translatedFormat('j M Y, H:i') }}@if ($refund->creator) · {{ $refund->creator->name }}@endif</dd>
                    @if ($refund->cancelled_at)
                        <dt class="text-ink-soft">{{ __('refunds.fields.cancelled') }}</dt>
                        <dd>{{ $refund->cancelled_at->translatedFormat('j M Y, H:i') }}@if ($refund->canceller) · {{ $refund->canceller->name }}@endif</dd>
                    @endif
                    <dt class="text-ink-soft">1C</dt>
                    <dd class="flex flex-wrap items-center gap-1.5">@if ($refund->sync_state)<x-crm.sync-badge :state="$refund->sync_state" />@endif<span class="font-mono">{{ $refund->external_1c_number ?? '—' }}</span></dd>
                </dl>
            </x-crm.panel-section>
            <x-crm.panel-section name="refund-history" :title="__('crm.documents.history')">
                <x-crm.status-timeline :history="$refund->statusHistory" :statuses="$status" />
            </x-crm.panel-section>
        </x-slot:sections>

        @if ($refund->status === $status::Cancelled && filled($refund->external_1c_id))
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-cancel-in-1c>{{ __('refunds.alerts.cancel_in_1c', ['number' => $refund->external_1c_number ?? $refund->number]) }}</div>
        @endif
        @if ($paidAfterCancel)
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-alert="paid-after-cancel">{{ __('refunds.alerts.paid_after_cancel') }}</div>
        @elseif ($refund->status === $status::Paid && (float) $refund->paid_amount < (float) $refund->amount)
            <div class="rounded-[11px] border border-line bg-info-bg px-4 py-3 text-sm text-info-fg" role="note" data-alert="paid-less">{{ __('refunds.alerts.paid_less', ['paid' => \App\Services\Documents\OfferDocument::money($refund->paid_amount), 'amount' => \App\Services\Documents\OfferDocument::money($refund->amount), 'diff' => \App\Services\Documents\OfferDocument::money((float) $refund->amount - (float) $refund->paid_amount)]) }}</div>
        @elseif ($refund->status === $status::Paid && (float) $refund->paid_amount > (float) $refund->amount)
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-alert="paid-more">{{ __('refunds.alerts.paid_more', ['paid' => \App\Services\Documents\OfferDocument::money($refund->paid_amount), 'amount' => \App\Services\Documents\OfferDocument::money($refund->amount)]) }}</div>
        @endif

        <section class="overflow-hidden rounded-[14px] border border-line bg-white" data-refund-movement>
            <div class="border-b border-line px-4 py-4 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('refunds.movement.title') }}</h2></div>
            <div class="grid gap-4 px-4 py-4 text-sm sm:grid-cols-2 sm:px-4.5">
                <div>
                    <div class="text-[12.5px] text-ink-soft">{{ __('refunds.fields.amount') }}</div>
                    <div class="text-[22px] font-bold"><x-crm.money :amount="$refund->amount" /></div>
                    @if ($refund->status === $status::Paid)<div class="font-semibold text-ok-fg">{{ __('refunds.movement.paid', ['amount' => \App\Services\Documents\OfferDocument::money($refund->paid_amount), 'date' => $refund->paid_at?->translatedFormat('j M')]) }}</div>@endif
                </div>
                <div class="min-w-0" data-account-snapshot>
                    <div class="text-[12.5px] text-ink-soft">{{ __('refunds.fields.account') }}</div>
                    <div class="font-semibold break-words">{{ $snapshot['holder'] ?? '—' }}</div>
                    <div class="break-words">{{ $snapshot['bank_name'] ?? '' }}@if (! empty($snapshot['mfo'])) · {{ __('offer_document.mfo') }} {{ $snapshot['mfo'] }}@endif</div>
                    <div class="font-mono break-all">{{ auth()->user()->hasAnyRole(config('crm.bank_numbers_visible_to', [])) ? ($snapshot['account_number'] ?? '—') : \App\Services\Companies\BankAccounts::mask($snapshot['account_number'] ?? null) }}</div>
                    <p class="mt-1 text-[12px] text-ink-soft">{{ __('refunds.movement.snapshot') }}</p>
                </div>
            </div>
            @if ($refund->payment)
                <div class="border-t border-line px-4 py-3 text-sm sm:px-4.5" data-refund-payment>
                    <div class="mb-1 text-[12.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('refunds.movement.outgoing') }}</div>
                    <a href="{{ route('crm.payments.show', $refund->payment) }}" class="font-mono font-semibold text-primary hover:underline">{{ $refund->payment->number }}</a>
                    <span class="text-ink-soft">· 1C {{ $refund->payment->external_1c_number ?? '—' }} · {{ $refund->payment->paid_at?->translatedFormat('j M') }}</span>
                    <x-crm.money :amount="$refund->payment->amount" class="float-right font-semibold" />
                </div>
            @endif
        </section>
    </x-crm.document-page>
</div>
