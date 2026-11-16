{{--
    Return… / Approve… for an approver on a waiting receipt (S12 spec §3.6), in the panel and the sticky bar ($bar).
    Approve is disabled with its reason on an own receipt (not the sole admin, D3) or while an expense can't be split
    (weight missing, by-hand shares not adding up); the confirm lists what approving does. Re-checked under the locks.
--}}
@php($bar = $bar ?? false)
@php($canApprove = $user->can('approve', $receipt))
@php($splitError = $money && $landed ? collect($landed['errors'])->first() : null)
@php($self = \App\Services\Documents\GoodsReceiptWorkflow::isSelfApproval($receipt, $user))
@php($reason = ! $canApprove ? __('purchasing.gr.own_receipt_hint', ['name' => \App\Livewire\Crm\Purchasing\PurchaseOrderFacts::otherAdmins($user)]) : $splitError)
@php($active = $expenses->whereNull('cancelled_at'))
@php($mixed = $active->contains(fn ($expense) => $expense->allocation_method === \App\Enums\ExpenseAllocationMethod::Qty) && $receipt->items->filter(fn ($item) => (float) $item->qty_received > 0)->map(fn ($item) => $this->poItems[$item->purchase_order_item_id]?->unit)->unique()->count() > 1)
@if ($bar)
    @if ($reason)<span class="mr-auto text-[12.5px] text-warn-fg" data-approve-blocked>{{ $reason }}</span>@endif
    <x-crm.panel-action icon="restore" :label="__('purchasing.actions.return')" class="!w-auto" data-action="return-bar"
                        wire-action="returnReceipt" :confirm-title="__('purchasing.gr.return_title', ['number' => $receipt->number])"
                        :confirm-body="__('purchasing.gr.return_body')" :confirm-label="__('purchasing.actions.return')" :confirm-busy="__('crm.confirm.working')"
                        confirm-reason="required" :confirm-reason-label="__('purchasing.fields.comment')" />
@else
    <x-crm.panel-action icon="restore" :label="__('purchasing.actions.return')" data-action="return"
                        wire-action="returnReceipt" :confirm-title="__('purchasing.gr.return_title', ['number' => $receipt->number])"
                        :confirm-body="__('purchasing.gr.return_body')" :confirm-label="__('purchasing.actions.return')" :confirm-busy="__('crm.confirm.working')"
                        confirm-reason="required" :confirm-reason-label="__('purchasing.fields.comment')" />
@endif
<x-crm.panel-action variant="primary" icon="check" :label="__('purchasing.actions.approve')" :class="$bar ? '!w-auto' : ''" :data-action="$bar ? 'approve-bar' : 'approve'"
                    :disabled="$reason !== null" :hint="$bar ? null : ($reason ?? ($self ? __('purchasing.po.self_approval_hint') : null))"
                    x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from([
                        'title' => __('purchasing.gr.approve_title', ['number' => $receipt->number]),
                        'body' => __('purchasing.gr.approve_body'),
                        'summary' => array_values(array_filter([
                            [__('purchasing.fields.received'), \App\Services\Documents\OfferDocument::quantity($receipt->items->sum(fn ($item) => (float) $item->qty_received))],
                            [__('purchasing.fields.rejected'), \App\Services\Documents\OfferDocument::quantity($receipt->items->sum(fn ($item) => (float) $item->qty_rejected))],
                            [__('purchasing.gr.serials'), (string) $receipt->items->sum(fn ($item) => count($item->serialList()))],
                            $money ? [__('purchasing.gr.expenses'), $active->count().' · '.\App\Services\Documents\OfferDocument::money($active->sum('amount')).' '.__('crm.documents.currency')] : null,
                            [__('purchasing.gr.po_after'), $this->poStatusAfterApproval()->label()],
                        ])),
                        'warnings' => array_values(array_filter([$self ? __('purchasing.gr.self_approval_warning') : null, $mixed ? __('goods_receipts.warnings.mixed_units') : null])),
                        'note' => __('purchasing.gr.approve_next'),
                        'confirm' => __('purchasing.actions.approve'),
                        'busy' => __('crm.confirm.working'),
                        'tone' => 'primary',
                    ]) }}, { action: () => $wire.approveReceipt() }))" />
