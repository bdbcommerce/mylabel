{{--
    Panel sections (spec §3.2, §3.6): Details (supplier, document, POs, due date, bank check, source, matched by,
    edited by), Totals, Payments (from approval; Allocate / Remove only for payments.manage, payment links only for
    payments.view), 1C (from approval only), History. No investment data, ever.
--}}
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
@php($money = fn ($value) => \App\Services\Documents\OfferDocument::money($value).' '.($invoice->isUzs() ? __('crm.documents.currency') : $invoice->currency))
@php($pos = $invoice->items->map(fn ($item) => $item->purchaseOrderItem?->purchaseOrder)->filter()->unique('id')->values())
@php($approvedStates = [\App\Enums\SupplierInvoiceStatus::Approved, \App\Enums\SupplierInvoiceStatus::PartiallyPaid, \App\Enums\SupplierInvoiceStatus::Paid])
@php($approvedOrLater = in_array($invoice->status, $approvedStates, true))
@php($overdue = \App\Livewire\Crm\Purchasing\SupplierInvoices\InvoiceFlags::overdueDays($invoice))

<x-crm.panel-section name="si-details" :title="__('crm.documents.panel.details')">
    <dl class="{{ $dl }}">
        <dt class="text-ink-soft">{{ __('supplier_invoices.ui.header.supplier') }}</dt>
        <dd class="font-semibold break-words">
            @if ($invoice->company && $user->can('suppliers.view'))
                <a href="{{ route('crm.clients.show', $invoice->company) }}" class="text-primary hover:underline">{{ $invoice->company->displayName() }}</a>
            @else
                {{ $invoice->company?->displayName() ?? '—' }}
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('supplier_invoices.ui.details.document') }}</dt>
        <dd class="font-mono">{{ $invoice->supplier_number ?? '—' }}@if ($invoice->supplier_date) · {{ $invoice->supplier_date->format('d.m.Y') }}@endif</dd>
        <dt class="text-ink-soft">{{ __('supplier_invoices.ui.details.pos') }}</dt>
        <dd class="font-mono" data-pos>
            @forelse ($pos as $po)
                @if ($user->can('view', $po))<a href="{{ route('crm.purchase-orders.show', $po) }}" class="text-primary hover:underline">{{ $po->number }}</a>@else{{ $po->number }}@endif{{ $loop->last ? '' : ', ' }}
            @empty
                —
            @endforelse
        </dd>
        <dt class="text-ink-soft">{{ __('supplier_invoices.ui.header.due_date') }}</dt>
        <dd @class(['font-semibold text-bad-fg' => $overdue !== null])>{{ $invoice->due_date?->format('d.m.Y') ?? '—' }}@if ($overdue !== null) · {{ trans_choice('supplier_invoices.ui.flags.overdue', $overdue, ['days' => $overdue]) }}@endif</dd>
        <dt class="text-ink-soft">{{ __('supplier_invoices.ui.details.source') }}</dt>
        <dd>{{ __('supplier_invoices.ui.source.group') }} · {{ $invoice->telegram_sender_name ?? '—' }}@if ($invoice->submitter) → {{ $invoice->submitter->name }}@endif</dd>
        <dt class="text-ink-soft">{{ __('supplier_invoices.ui.details.parse') }}</dt>
        <dd>{{ $invoice->parse_state?->label() ?? '—' }}@if ($invoice->ocr_confidence !== null) · {{ rtrim(rtrim((string) $invoice->ocr_confidence, '0'), '.') }}%@endif</dd>
        @if ($editors !== [])
            <dt class="text-ink-soft">{{ __('supplier_invoices.ui.details.edited_by') }}</dt>
            <dd>{{ implode(', ', $editors) }}</dd>
        @endif
        @if ($invoice->matched_at)
            <dt class="text-ink-soft">{{ __('supplier_invoices.ui.details.matched_by') }}</dt>
            <dd>{{ $invoice->matcher?->name ?? __('supplier_invoices.ui.details.system') }} · {{ $invoice->matched_at->translatedFormat('j M Y H:i') }}</dd>
        @endif
        @if ($invoice->approved_at)
            <dt class="text-ink-soft">{{ __('supplier_invoices.ui.details.approved_by') }}</dt>
            <dd>{{ $invoice->approver?->name ?? __('supplier_invoices.ui.flags.auto') }} · {{ $invoice->approved_at->translatedFormat('j M Y H:i') }}</dd>
        @endif
        @if ($invoice->is_prepayment)
            <dt class="text-ink-soft">{{ __('supplier_invoices.ui.flags.prepayment') }}</dt>
            <dd class="[overflow-wrap:anywhere]">{{ $invoice->prepayment_reason }}</dd>
        @endif
        @if ($invoice->approve_anyway_reason)
            <dt class="text-ink-soft">{{ __('supplier_invoices.ui.flags.anyway') }}</dt>
            <dd class="[overflow-wrap:anywhere]">{{ $invoice->approve_anyway_reason }}</dd>
        @endif
    </dl>
</x-crm.panel-section>

<x-crm.panel-section name="si-totals" :title="__('supplier_invoices.ui.totals.title')">
    <dl class="{{ $dl }}" data-totals>
        <dt class="text-ink-soft">{{ __('supplier_invoices.ui.totals.subtotal') }}</dt><dd class="tabular-nums">{{ $money($invoice->subtotal) }}</dd>
        <dt class="text-ink-soft">{{ __('supplier_invoices.ui.totals.vat') }}</dt><dd class="tabular-nums">{{ $money($invoice->vat_total) }}</dd>
        <dt class="font-semibold">{{ __('supplier_invoices.ui.totals.total') }}</dt><dd class="font-bold tabular-nums">{{ $money($invoice->total) }}</dd>
    </dl>
</x-crm.panel-section>

@if ($approvedOrLater || $allocations->isNotEmpty())
    <x-crm.panel-section name="si-payments" :title="__('supplier_invoices.ui.payments.title')">
        <div class="px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-payments>
            <dl class="grid grid-cols-3 gap-2 rounded-lg bg-canvas px-3 py-2 text-center">
                <div><dt class="text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.totals.total') }}</dt><dd class="font-semibold tabular-nums">{{ \App\Services\Documents\OfferDocument::money($invoice->total) }}</dd></div>
                <div><dt class="text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.payments.paid') }}</dt><dd class="font-semibold tabular-nums">{{ \App\Services\Documents\OfferDocument::money($invoice->paid_total) }}</dd></div>
                <div><dt class="text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.payments.remaining') }}</dt><dd class="font-semibold tabular-nums" data-remaining>{{ \App\Services\Documents\OfferDocument::money($invoice->remaining()) }}</dd></div>
            </dl>
            <ul class="mt-2 divide-y divide-line">
                @forelse ($allocations as $allocation)
                    @php($active = $allocation->isActive())
                    <li class="flex flex-wrap items-center gap-2 py-2" wire:key="allocation-{{ $allocation->id }}" data-allocation="{{ $allocation->id }}">
                        <span @class(['min-w-0 flex-1', 'line-through text-ink-soft' => ! $active])>
                            @if ($allocation->payment && $user->can('view', $allocation->payment))
                                <a href="{{ route('crm.payments.show', $allocation->payment) }}" class="font-mono text-primary hover:underline">{{ $allocation->payment->external_1c_number ?? $allocation->payment->number }}</a>
                            @else
                                <span class="font-mono">{{ $allocation->payment?->external_1c_number ?? $allocation->payment?->number }}</span>
                            @endif
                            <span class="block text-[12px] text-ink-soft">{{ $allocation->payment?->paid_at?->format('d.m.Y') }} · {{ $allocation->source?->value === 'auto' ? __('supplier_invoices.ui.payments.auto') : __('supplier_invoices.ui.payments.manual', ['name' => $allocation->creator?->name ?? '—']) }}@if (! $active) · {{ $allocation->removed_reason }}@endif</span>
                        </span>
                        <span class="font-semibold tabular-nums">{{ \App\Services\Documents\OfferDocument::money($allocation->amount) }}</span>
                        @if ($active && $user->can('payments.manage'))
                            <button type="button" class="inline-flex size-11 cursor-pointer items-center justify-center rounded-[9px] text-bad-fg hover:bg-bad-bg sm:size-8" aria-label="{{ __('supplier_invoices.ui.payments.remove') }}" data-action="remove-allocation-{{ $allocation->id }}"
                                    x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.payments.remove_title')) }}, body: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.payments.remove_body')) }}, reason: 'required', confirm: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.payments.remove')) }}, busy: {{ \Illuminate\Support\Js::from(__('crm.confirm.working')) }}, tone: 'danger', action: (input) => $wire.removeAllocation({{ $allocation->id }}, input.reason) })">
                                <x-crm.icon name="close" :size="15" />
                            </button>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-ink-soft">{{ __('supplier_invoices.ui.payments.none') }}</li>
                @endforelse
            </ul>
            @if ($this->payableWith->isNotEmpty())
                <form class="mt-2 flex flex-col gap-2 border-t border-dashed border-line pt-3" data-allocate-form
                      x-on:submit.prevent="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.payments.allocate_title')) }}, body: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.payments.allocate_body')) }}, confirm: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.payments.allocate')) }}, busy: {{ \Illuminate\Support\Js::from(__('crm.confirm.working')) }}, tone: 'primary', action: () => $wire.allocate() })">
                    <label for="si-allocate-payment" class="text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.payments.payment') }}</label>
                    <select id="si-allocate-payment" wire:model="allocatePaymentId" class="min-h-11 rounded-lg border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]">
                        <option value="">—</option>
                        @foreach ($this->payableWith as $payment)
                            <option value="{{ $payment->id }}" wire:key="payable-{{ $payment->id }}">{{ $payment->external_1c_number ?? $payment->number }} · {{ $payment->paid_at?->format('d.m.Y') }} · {{ \App\Services\Documents\OfferDocument::money($payment->unallocated_amount) }}</option>
                        @endforeach
                    </select>
                    <label for="si-allocate-amount" class="text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.payments.amount') }}</label>
                    <input id="si-allocate-amount" type="text" inputmode="numeric" wire:model="allocateAmount" class="min-h-11 rounded-lg border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]" aria-describedby="si-allocate-hint">
                    <p id="si-allocate-hint" class="text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.payments.amount_hint') }}</p>
                    <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-4 font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]" data-action="allocate">{{ __('supplier_invoices.ui.payments.allocate') }}</button>
                </form>
            @endif
        </div>
    </x-crm.panel-section>
@endif

@if ($approvedOrLater || filled($invoice->external_1c_id))
    <x-crm.panel-section name="si-1c" title="1C">
        <dl class="{{ $dl }}" data-one-c>
            <dt class="text-ink-soft">{{ __('purchasing.fields.state') }}</dt>
            <dd>@if ($invoice->sync_state)<x-crm.sync-badge :state="$invoice->sync_state" :awaiting="$oneCAwaitsReceipts ? 'receipt' : null" />@else — @endif</dd>
            <dt class="text-ink-soft">{{ __('purchasing.fields.one_c_number') }}</dt>
            <dd class="font-mono">{{ $invoice->external_1c_number ?? '—' }}</dd>
            @if ($invoice->synced_at)
                <dt class="text-ink-soft">{{ __('supplier_invoices.ui.details.synced') }}</dt>
                <dd>{{ $invoice->synced_at->translatedFormat('j M Y H:i') }}</dd>
            @endif
        </dl>
    </x-crm.panel-section>
@endif

<x-crm.panel-section name="si-history" :title="__('crm.documents.history')">
    <x-crm.status-timeline :history="$invoice->statusHistory" :statuses="\App\Enums\SupplierInvoiceStatus::class" />
</x-crm.panel-section>
