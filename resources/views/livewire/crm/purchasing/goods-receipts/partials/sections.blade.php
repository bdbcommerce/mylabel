{{-- A receipt's panel sections: details (and the editable header while counting), 1C, history. No money. --}}
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
<x-crm.panel-section name="gr-details" :title="__('crm.documents.panel.details')">
    <dl class="{{ $dl }}">
        <dt class="text-ink-soft">{{ __('purchasing.fields.po') }}</dt>
        <dd class="font-mono font-semibold">
            @if ($receipt->purchaseOrder && $user->can('view', $receipt->purchaseOrder))
                <a href="{{ route('crm.purchase-orders.show', $receipt->purchaseOrder) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0">{{ $receipt->purchaseOrder->number }}</a>
            @else
                {{ $receipt->purchaseOrder?->number }}
            @endif
        </dd>
        <dt class="text-ink-soft">{{ __('purchasing.fields.supplier') }}</dt>
        <dd class="font-semibold break-words">{{ $receipt->company?->displayName() }}</dd>
        <dt class="text-ink-soft">{{ __('purchasing.fields.warehouse') }}</dt>
        <dd>{{ $receipt->warehouse?->code }} · {{ $receipt->warehouse?->name }}</dd>
        @unless ($editing)
            <dt class="text-ink-soft">{{ __('purchasing.fields.received_at') }}</dt>
            <dd>{{ $receipt->received_at?->translatedFormat('j M Y H:i') }} · {{ $receipt->receiver?->name }}</dd>
            <dt class="text-ink-soft">{{ __('purchasing.fields.delivery_note') }}</dt>
            <dd>{{ $receipt->supplier_delivery_note ?? '—' }}</dd>
        @endunless
        @if ($receipt->approved_at)
            <dt class="text-ink-soft">{{ __('purchasing.fields.approved') }}</dt>
            <dd>{{ $receipt->approver?->name }} · {{ $receipt->approved_at->translatedFormat('j M Y H:i') }}</dd>
        @endif
    </dl>
    @if ($editing)
        <div class="flex flex-col gap-2 border-t border-dashed border-line px-4 py-3 sm:px-4.5" data-receipt-header>
            <label for="gr-received-at" class="text-[12.5px] font-semibold">{{ __('purchasing.fields.received_at') }}</label>
            <input id="gr-received-at" type="datetime-local" wire:model="receivedAt" max="{{ now()->format('Y-m-d\TH:i') }}" class="{{ $inputClass }}" aria-describedby="gr-received-hint">
            <p id="gr-received-hint" class="text-[12px] text-ink-soft">{{ __('purchasing.gr.received_hint') }}</p>
            <label for="gr-delivery-note" class="text-[12.5px] font-semibold">{{ __('purchasing.fields.delivery_note') }}</label>
            <input id="gr-delivery-note" type="text" maxlength="64" wire:model="deliveryNote" class="{{ $inputClass }}">
            <label for="gr-notes" class="text-[12.5px] font-semibold">{{ __('purchasing.fields.notes') }}</label>
            <textarea id="gr-notes" rows="2" wire:model="notes" class="{{ $inputClass }} py-2"></textarea>
        </div>
    @elseif ($receipt->notes)
        <p class="px-4 pb-4 text-sm whitespace-pre-line sm:px-4.5 sm:text-[13px]">{{ $receipt->notes }}</p>
    @endif
</x-crm.panel-section>

@include('livewire.crm.purchasing.supplier-invoices.partials.po-section', ['forReceipt' => $receipt])

@if ($receipt->isPosted() || filled($receipt->external_1c_id))
    <x-crm.panel-section name="gr-1c" title="1C">
        <dl class="{{ $dl }}" data-one-c>
            <dt class="text-ink-soft">{{ __('purchasing.fields.state') }}</dt>
            <dd>@if ($receipt->sync_state)<x-crm.sync-badge :state="$receipt->sync_state" :awaiting="$receipt->awaitsPurchaseOrderInOneC() ? 'purchase_order' : null" />@else {{ __('purchasing.gr.not_sent') }} @endif</dd>
            <dt class="text-ink-soft">{{ __('purchasing.fields.one_c_number') }}</dt>
            <dd class="font-mono">{{ $receipt->external_1c_number ?? '—' }}</dd>
        </dl>
    </x-crm.panel-section>
@endif

<x-crm.panel-section name="gr-history" :title="__('crm.documents.history')">
    <x-crm.status-timeline :history="$receipt->statusHistory" :statuses="\App\Enums\GoodsReceiptStatus::class" />
</x-crm.panel-section>
