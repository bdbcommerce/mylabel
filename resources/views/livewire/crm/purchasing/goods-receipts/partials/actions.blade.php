{{-- A receipt's panel commands by state (S12 spec §3.5–§3.7). Not rendered when the role can't take them. --}}
@if ($receipt->isWaiting())
    @can('decide', $receipt)
        @include('livewire.crm.purchasing.goods-receipts.partials.decide', ['bar' => false])
    @endcan
    @can('withdraw', $receipt)
        <x-crm.panel-action icon="undo" :label="__('purchasing.actions.withdraw')" wire:click="withdrawReceipt" wire:loading.attr="disabled" data-action="withdraw" />
    @endcan
@endif

@if ($editing)
    <x-crm.panel-action variant="danger" icon="trash" :label="__('purchasing.actions.delete')" data-action="delete" wire-action="deleteReceipt"
                        :confirm-title="__('purchasing.gr.delete_title', ['number' => $receipt->number])" :confirm-body="__('purchasing.gr.delete_body')"
                        :confirm-label="__('purchasing.actions.delete')" :confirm-busy="__('crm.confirm.working')" x-on:click.capture="window.crmLeaving = true" />
@endif

@if ($receipt->status !== \App\Enums\GoodsReceiptStatus::Cancelled)
    <x-crm.panel-action icon="printer" :label="__('purchasing.gr.sheet')" :href="route('crm.goods-receipts.print', $receipt)" target="_blank" rel="noopener" data-action="print-sheet" />
@endif

@can('cancel', $receipt)
    @php($gone = $receipt->items->flatMap->equipment->filter(fn ($unit) => $unit->status !== \App\Enums\EquipmentStatus::InStock))
    <div class="mt-1 border-t border-dashed border-line pt-3">
        <x-crm.panel-action variant="danger" icon="close" :label="__('purchasing.actions.cancel_receipt')" data-action="cancel"
                            :disabled="$gone->isNotEmpty()" :hint="$gone->isNotEmpty() ? __('goods_receipts.errors.cancel_units_gone', ['serials' => $gone->pluck('serial_number')->implode(', ')]) : null"
                            wire-action="cancelReceipt"
                            :confirm-title="__('purchasing.gr.cancel_title', ['number' => $receipt->number])"
                            :confirm-body="__('purchasing.gr.cancel_body')"
                            :confirm-warnings="array_values(array_filter([($numbers = collect([$receipt->external_1c_number])->merge($money ? $expenses->whereNull('cancelled_at')->pluck('external_1c_number') : [])->filter())->isNotEmpty() ? __('purchasing.gr.cancel_in_1c', ['numbers' => $numbers->implode(', ')]) : null]))"
                            :confirm-label="__('purchasing.actions.cancel_receipt_confirm')" :confirm-busy="__('crm.confirm.working')"
                            confirm-reason="required" :confirm-reason-label="__('purchasing.fields.reason')" />
    </div>
@endcan
