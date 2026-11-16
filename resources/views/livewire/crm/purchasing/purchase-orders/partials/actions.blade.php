{{--
    A PO's commands by state (S12 spec §3.4), shared by the page and the list's quick view. Commands a role can't take
    are not rendered; disabled-with-reason only where the reason teaches (own PO approval, Close / Cancel while a
    receipt is open, Cancel after a posted receipt). Each is re-checked on the server under the lock.
--}}
@php($user = auth()->user())
@php($po = $purchaseOrder)
@php($facts = $facts ?? \App\Livewire\Crm\Purchasing\PurchaseOrderFacts::for($po))
@php($money = \App\Services\Documents\PurchaseOrderView::showsMoney($user, $po))
@php($status = \App\Enums\PurchaseOrderStatus::class)
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
@php($threshold = $facts::threshold())

@if ($po->isDraft() && $user->can('updateLines', $po))
    <x-crm.panel-action variant="primary" icon="edit" :label="__('purchasing.actions.edit')" :href="route('crm.purchase-orders.edit', $po)" data-action="edit" />
@endif

@if ($po->status === $status::PendingApproval)
    <p class="rounded-[9px] border border-amber-200 bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" data-waiting-note>
        {{ trans_choice('purchasing.po.waiting_note', $facts::waitingDays($po), ['days' => $facts::waitingDays($po)]) }}
    </p>
@endif

@can('decide', $po)
    @php($canApprove = $user->can('approve', $po))
    @php($selfApproval = \App\Services\Documents\PurchaseOrderWorkflow::isSelfApproval($po, $user))
    <x-crm.panel-action variant="primary" icon="check" :label="__('purchasing.actions.approve')" data-action="approve"
                        :disabled="! $canApprove"
                        :hint="$canApprove ? ($selfApproval ? __('purchasing.po.self_approval_hint') : null) : __('purchasing.po.own_po_hint', ['name' => \App\Livewire\Crm\Purchasing\PurchaseOrderFacts::otherAdmins($user)])"
                        x-on:click="$store.confirm.ask({
                            title: {{ $js(__('purchasing.po.approve_title', ['number' => $po->number])) }},
                            body: {{ $js(__('purchasing.po.approve_body')) }},
                            summary: {{ $js(array_values(array_filter([
                                [__('purchasing.fields.supplier'), $po->company?->displayName() ?? '—'],
                                $money ? [__('purchasing.fields.total'), \App\Services\Documents\OfferDocument::money($po->total).' '.__('crm.documents.currency')] : null,
                            ]))) }},
                            warnings: {{ $js($selfApproval ? [__('purchasing.po.self_approval_warning')] : []) }},
                            confirm: {{ $js(__('purchasing.actions.approve')) }},
                            busy: {{ $js(__('crm.confirm.working')) }},
                            tone: 'primary',
                            action: () => $wire.approvePurchaseOrder(),
                        })" />
    <x-crm.panel-action icon="restore" :label="__('purchasing.actions.return')" data-action="return"
                        wire-action="returnPurchaseOrder"
                        :confirm-title="__('purchasing.po.return_title', ['number' => $po->number])"
                        :confirm-body="__('purchasing.po.return_body')"
                        :confirm-label="__('purchasing.actions.return')" :confirm-busy="__('crm.confirm.working')"
                        confirm-reason="required" :confirm-reason-label="__('purchasing.fields.comment')" />
@endcan

@can('withdraw', $po)
    <x-crm.panel-action icon="undo" :label="__('purchasing.actions.withdraw')" wire:click="withdrawPurchaseOrder" wire:loading.attr="disabled" data-action="withdraw" />
@endcan

@can('submit', $po)
    @php($pending = \App\Services\Documents\PurchaseOrderWorkflow::needsApproval($po->total))
    <x-crm.panel-action variant="primary" icon="send" :label="__('purchasing.actions.submit')" data-action="submit"
                        :disabled="$po->items->isEmpty()" :hint="$po->items->isEmpty() ? __('purchasing.po.submit_needs_lines') : null"
                        x-on:click="$store.confirm.ask({
                            title: {{ $js(__('purchasing.po.submit_title', ['number' => $po->number])) }},
                            body: {{ $js($pending ? __('purchasing.po.submit_body_pending') : __('purchasing.po.submit_outcome_auto')) }},
                            warnings: {{ $js($pending ? [$threshold === null ? __('purchasing.po.submit_outcome_no_threshold') : __('purchasing.po.submit_outcome_pending', ['threshold' => \App\Services\Documents\OfferDocument::money($threshold)])] : []) }},
                            confirm: {{ $js(__('purchasing.actions.submit')) }},
                            busy: {{ $js(__('crm.confirm.working')) }},
                            tone: 'primary',
                            action: () => $wire.submitPurchaseOrder(),
                        })" />
@endcan

@if (in_array($po->status, \App\Policies\GoodsReceiptPolicy::RECEIVABLE, true) && $user->can('create', [\App\Models\GoodsReceipt::class, $po]))
    <x-crm.panel-action variant="primary" icon="truck" :label="__('purchasing.actions.receive')" data-action="receive"
                        :disabled="! $facts->canReceiveMore()" :hint="$facts->canReceiveMore() ? null : __('purchasing.po.nothing_to_receive')"
                        wire:click="receiveGoods" wire:loading.attr="disabled" />
@endif

@can('markSent', $po)
    <x-crm.panel-action icon="send" :label="__('purchasing.actions.mark_sent')" :hint="__('purchasing.po.mark_sent_hint')"
                        wire:click="markPurchaseOrderSent" wire:loading.attr="disabled" data-action="mark-sent" />
@endcan

@if ($money)
    <div class="mt-1">
        <div class="mb-1.5 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('purchasing.po.document') }}</div>
        <div class="grid grid-cols-2 gap-2">
            <x-crm.panel-action icon="printer" :label="__('crm.offer_ui.print')" :href="route('crm.purchase-orders.print', $po)" target="_blank" rel="noopener" data-action="print" />
            <x-crm.panel-action icon="download" :label="__('crm.offer_ui.pdf')" :href="route('crm.purchase-orders.pdf', $po)" data-action="pdf" data-guard-skip />
        </div>
    </div>
@endif

@can('reopen', $po)
    <x-crm.panel-action icon="edit" :label="__('purchasing.actions.reopen')" data-action="reopen"
                        :disabled="$hasReceipt = $po->goodsReceipts->contains(fn ($receipt) => $receipt->status !== \App\Enums\GoodsReceiptStatus::Cancelled)"
                        :hint="$hasReceipt ? __('purchasing.po.reopen_blocked') : null"
                        wire-action="reopenPurchaseOrder"
                        :confirm-title="__('purchasing.po.reopen_title', ['number' => $po->number])"
                        :confirm-body="__('purchasing.po.reopen_body')"
                        :confirm-label="__('purchasing.actions.reopen')" :confirm-busy="__('crm.confirm.working')"
                        confirm-reason="required" :confirm-reason-label="__('purchasing.fields.reason')" />
@endcan

@can('closeRemaining', $po)
    @php($open = $po->items->map(fn ($item) => [$item->name, \App\Services\Documents\OfferDocument::quantity(max(0, (float) $item->qty - $facts->receivedOf($item->id))).' '.\App\Models\Product::unitLabel($item->unit)])->filter(fn ($row) => ! str_starts_with($row[1], '0 '))->values()->all())
    <x-crm.panel-action icon="ban" :label="__('purchasing.actions.close')" data-action="close"
                        :disabled="$facts->openReceipt !== null"
                        :hint="$facts->openReceipt ? __('purchasing.po.close_blocked', ['number' => $facts->openReceipt->number]) : null"
                        wire-action="closePurchaseOrder"
                        :confirm-title="__('purchasing.po.close_title', ['number' => $po->number])"
                        :confirm-body="__('purchasing.po.close_body')"
                        :confirm-summary="$open"
                        :confirm-label="__('purchasing.actions.close')" :confirm-busy="__('crm.confirm.working')"
                        confirm-reason="required" :confirm-reason-label="__('purchasing.fields.reason')" />
@endcan

@if ($po->isDraft() && $user->can('delete', $po))
    <div class="mt-1 border-t border-dashed border-line pt-3">
        <x-crm.panel-action variant="danger" icon="trash" :label="__('purchasing.actions.delete')" data-action="delete"
                            wire-action="deletePurchaseOrder"
                            :confirm-title="__('purchasing.po.delete_title', ['number' => $po->number])"
                            :confirm-body="__('purchasing.po.delete_body')"
                            :confirm-label="__('purchasing.actions.delete')" :confirm-busy="__('crm.confirm.working')" />
    </div>
@elseif ($user->can('cancel', $po) || ($po->status === $status::PartiallyReceived && $user->can('purchase-orders.manage')))
    @php($cancelBlocked = $facts->hasPosted ? __('purchase_orders.errors.cancel_received') : ($facts->openReceipt ? __('purchasing.po.close_blocked', ['number' => $facts->openReceipt->number]) : null))
    <div class="mt-1 border-t border-dashed border-line pt-3">
        <x-crm.panel-action variant="danger" icon="close" :label="__('purchasing.actions.cancel')" data-action="cancel"
                            :disabled="$cancelBlocked !== null" :hint="$cancelBlocked"
                            wire-action="cancelPurchaseOrder"
                            :confirm-title="__('purchasing.po.cancel_title', ['number' => $po->number])"
                            :confirm-body="__('purchasing.po.cancel_body')"
                            :confirm-warnings="array_values(array_filter([$po->sent_at ? __('purchasing.po.cancel_tell_supplier') : null, filled($po->external_1c_id) ? __('purchasing.po.cancel_in_1c', ['number' => $po->external_1c_number ?? $po->number]) : null]))"
                            :confirm-label="__('purchasing.actions.cancel_po_confirm')" :confirm-busy="__('crm.confirm.working')"
                            confirm-reason="required" :confirm-reason-label="__('purchasing.fields.reason')" />
    </div>
@endif
