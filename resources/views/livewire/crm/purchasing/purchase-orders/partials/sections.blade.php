{{--
    A PO's panel sections (S12 spec §3.4), shared by the page and the quick view ($quick: no inline header edit):
    Details (supplier as a link only with suppliers.view, B4) · Receipts (links only with goods-receipts.view) · Totals
    (money roles only, D2) · Internal note · 1C · History.
--}}
@php($quick = $quick ?? false)
@php($user = auth()->user())
@php($po = $purchaseOrder)
@php($money = \App\Services\Documents\PurchaseOrderView::showsMoney($user, $po))
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
@php($late = \App\Livewire\Crm\Purchasing\PurchaseOrderFacts::isLate($po))
@php($reason = fn (string $status) => $po->statusHistory->last(fn ($entry) => $entry->to_status === $status && $entry->from_status !== $status)?->comment)
@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')

@if ($po->status === \App\Enums\PurchaseOrderStatus::Cancelled)
    <div class="mx-4 mb-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg sm:mx-4.5" data-cancelled-alert>
        <b>{{ __('purchasing.po.cancelled') }}</b> {{ $reason('cancelled') }}
        @if ($po->needsManualOneCCancel())<span class="mt-1 block font-semibold" data-manual-1c>{{ __('purchasing.po.cancel_in_1c', ['number' => $po->external_1c_number ?? $po->number]) }}</span>@endif
    </div>
@elseif ($po->needsManualOneCClose())
    <div class="mx-4 mb-3 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg sm:mx-4.5" data-manual-1c>{{ __('purchasing.po.close_in_1c', ['number' => $po->external_1c_number ?? $po->number]) }}</div>
@endif

<x-crm.panel-section name="po-details" :title="__('crm.documents.panel.details')">
    <dl class="{{ $dl }}">
        <dt class="text-ink-soft">{{ __('purchasing.fields.supplier') }}</dt>
        <dd class="font-semibold break-words" data-supplier>
            @if ($po->company && $user->can('suppliers.view'))
                <a href="{{ route('crm.clients.show', $po->company) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-supplier-link>{{ $po->company->displayName() }}</a>
            @else
                {{ $po->company?->displayName() }}
            @endif
            <span class="block text-[12px] font-normal text-ink-soft">{{ $po->company?->is_foreign ? collect([$po->company->country, $po->company->foreign_registration_no])->filter()->implode(' · ') : ($po->company?->tax_id ? __('purchasing.fields.stir').' '.$po->company->tax_id : '') }}</span>
        </dd>
        <dt class="text-ink-soft">{{ __('purchasing.fields.warehouse') }}</dt>
        <dd>{{ $po->warehouse?->code }} · {{ $po->warehouse?->name }}</dd>
        <dt class="text-ink-soft">{{ __('purchasing.fields.expected_at') }}</dt>
        <dd @class(['font-semibold text-bad-fg' => $late]) data-expected-at>{{ $po->expected_at?->translatedFormat('j M Y') ?? __('purchasing.po.no_date') }}@if ($late) · {{ __('purchasing.po.late') }}@endif</dd>
        <dt class="text-ink-soft">{{ __('purchasing.fields.supplier_ref') }}</dt>
        <dd>{{ $po->supplier_ref ?? '—' }}</dd>
        <dt class="text-ink-soft">{{ __('purchasing.fields.currency') }}</dt>
        <dd>{{ $po->currency }} · {{ strtoupper($po->language) }}</dd>
        <dt class="text-ink-soft">{{ __('purchasing.fields.created') }}</dt>
        <dd>{{ $po->creator?->name ?? '—' }} · {{ $po->created_at?->translatedFormat('j M Y') }}</dd>
        @if ($po->submitted_at)
            <dt class="text-ink-soft">{{ __('purchasing.fields.submitted') }}</dt>
            <dd>{{ $po->submitter?->name ?? '—' }} · {{ $po->submitted_at->translatedFormat('j M Y H:i') }}</dd>
        @endif
        @if ($po->approved_at)
            <dt class="text-ink-soft">{{ __('purchasing.fields.approved') }}</dt>
            <dd data-approved>{{ $po->approved_by ? $po->approver?->name : __('purchasing.po.auto_approved_note') }} · {{ $po->approved_at->translatedFormat('j M Y H:i') }}</dd>
        @endif
    </dl>

    @if (! $quick && ! $po->isDraft() && $user->can('update', $po))
        <form wire:submit="saveHeader" class="border-t border-dashed border-line px-4 py-3 sm:px-4.5" data-header-form>
            <p class="mb-2 text-[12.5px] text-ink-soft">{{ __('purchasing.po.header_hint') }}</p>
            <label for="po-expected" class="mb-1 block text-[12.5px] font-semibold">{{ __('purchasing.fields.expected_at') }}</label>
            <input id="po-expected" type="date" wire:model="expectedAt" class="{{ $inputClass }}">
            <label for="po-ref" class="mt-2 mb-1 block text-[12.5px] font-semibold">{{ __('purchasing.fields.supplier_ref') }}</label>
            <input id="po-ref" type="text" maxlength="64" wire:model="supplierRef" class="{{ $inputClass }}">
            @error('header')<p class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
            <button type="submit" class="mt-2 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]" wire:loading.attr="disabled">{{ __('purchasing.actions.save') }}</button>
        </form>
    @endif
</x-crm.panel-section>

@if ($po->goodsReceipts->isNotEmpty())
    <x-crm.panel-section name="po-receipts" :title="__('purchasing.po.receipts')">
        <ul class="divide-y divide-line px-4 pb-3 text-sm sm:px-4.5 sm:text-[13px]" data-receipts>
            @foreach ($po->goodsReceipts as $receipt)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2" wire:key="po-receipt-{{ $receipt->id }}">
                    @if ($user->can('view', $receipt))
                        <a href="{{ route('crm.goods-receipts.show', $receipt) }}" class="inline-flex min-h-11 items-center font-mono font-semibold text-primary hover:underline sm:min-h-0">{{ $receipt->number }}</a>
                    @else
                        <span class="font-mono font-semibold">{{ $receipt->number }}</span>
                    @endif
                    <span class="flex items-center gap-1.5">
                        @include('livewire.crm.purchasing.goods-receipts.partials.status-badge', ['receipt' => $receipt])
                        <span class="text-ink-soft">{{ $receipt->received_at?->translatedFormat('j M') }}</span>
                    </span>
                </li>
            @endforeach
        </ul>
    </x-crm.panel-section>
@endif

@unless ($quick)
    @include('livewire.crm.purchasing.supplier-invoices.partials.po-section', ['purchaseOrder' => $po, 'forReceipt' => null])
@endunless

@if ($money)
    <x-crm.panel-section name="po-totals" :title="__('crm.documents.panel.totals')">
        <dl class="{{ $dl }}" data-totals>
            <dt class="text-ink-soft">{{ __('purchasing.fields.subtotal') }}</dt>
            <dd class="text-right"><x-crm.money :amount="$po->subtotal" /></dd>
            <dt class="text-ink-soft">{{ __('purchasing.fields.vat') }}</dt>
            <dd class="text-right"><x-crm.money :amount="$po->vat_total" /></dd>
            <dt class="font-semibold">{{ __('purchasing.fields.total') }}</dt>
            <dd class="text-right font-bold"><x-crm.money :amount="$po->total" /></dd>
        </dl>
        <p class="px-4 pb-3 text-[12px] text-ink-soft sm:px-4.5">{{ __('purchasing.po.threshold_note') }}</p>
    </x-crm.panel-section>
@endif

{{-- S12b spec §3.7: the investment tag, admin / finance only (the section doesn't exist for anyone else). --}}
@if ($user->can('investments.view'))
    @include('livewire.crm.investments.partials.po-section', ['po' => $po])
@endif

@if ($po->notes)
    <x-crm.panel-section name="po-note" :title="__('purchasing.fields.notes')">
        <p class="px-4 pb-4 text-sm whitespace-pre-line sm:px-4.5 sm:text-[13px]">{{ $po->notes }}</p>
    </x-crm.panel-section>
@endif

@if (in_array($po->status, \App\Models\PurchaseOrder::ONE_C_STATUSES, true) || filled($po->external_1c_id))
    <x-crm.panel-section name="po-1c" title="1C">
        <dl class="{{ $dl }}" data-one-c>
            <dt class="text-ink-soft">{{ __('purchasing.fields.state') }}</dt>
            <dd>
                @if ($po->sync_state)<x-crm.sync-badge :state="$po->sync_state" :awaiting="$po->awaitsSupplierInOneC() ? 'supplier' : null" />@else — @endif
                @if ($po->awaitsSupplierInOneC() && $po->supplierNeedsManualOneCLink())<span class="mt-1 block text-[12.5px] text-ink-soft" data-manual-link-hint>{{ __('purchasing.one_c.manual_link_hint') }}</span>@endif
            </dd>
            <dt class="text-ink-soft">{{ __('purchasing.fields.one_c_number') }}</dt>
            <dd class="font-mono">{{ $po->external_1c_number ?? '—' }}</dd>
        </dl>
    </x-crm.panel-section>
@endif

@include('livewire.crm.tasks.partials.mount', ['record' => $po])

<x-crm.panel-section name="po-history" :title="__('crm.documents.history')">
    <x-crm.status-timeline :history="$quick ? $po->statusHistory->slice(-3) : $po->statusHistory" :statuses="\App\Enums\PurchaseOrderStatus::class" />
</x-crm.panel-section>
