{{-- The panel commands by state (spec §3.4); a command the role can't take isn't rendered. --}}
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
@php($status = $invoice->status)
@php($rejectRefusal = $status === \App\Enums\SupplierInvoiceStatus::Approved ? \App\Services\Payments\SupplierInvoicePayments::allocationRefusal($invoice) : null)
@php($codes = array_column($checks, 'code'))
@php($preselect = in_array('duplicate', $codes, true) ? 'duplicate' : (in_array('not_invoice', $codes, true) ? 'not_an_invoice' : ''))

@include('livewire.crm.purchasing.supplier-invoices.partials.primary')

@if ($invoice->isOpen() && $user->can('update', $invoice))
    @if ($invoice->is_prepayment)
        <x-crm.panel-action icon="undo" :label="__('supplier_invoices.ui.actions.unmark_prepayment')" data-action="unmark-prepayment" :disabled="$reading"
                            wire-action="unmarkPrepayment" :confirm-title="__('supplier_invoices.ui.dialogs.unmark_title')" :confirm-body="__('supplier_invoices.ui.dialogs.unmark_body')"
                            :confirm-busy="__('crm.confirm.working')" />
    @else
        <x-crm.panel-action icon="bank" :label="__('supplier_invoices.ui.actions.prepayment')" data-action="prepayment" :disabled="$reading"
                            wire-action="markPrepayment" :confirm-title="__('supplier_invoices.ui.dialogs.prepayment_mark_title')" :confirm-body="__('supplier_invoices.ui.dialogs.prepayment_mark_body')"
                            :confirm-label="__('supplier_invoices.ui.actions.prepayment_confirm')" :confirm-busy="__('crm.confirm.working')"
                            confirm-reason="required" :confirm-reason-label="__('supplier_invoices.ui.dialogs.reason')" />
    @endif
@endif

@if ($status === \App\Enums\SupplierInvoiceStatus::Matched && $user->can('sendBack', $invoice))
    <x-crm.panel-action icon="restore" :label="__('supplier_invoices.ui.actions.send_back')" data-action="send-back"
                        wire-action="sendBack" :confirm-title="__('supplier_invoices.ui.dialogs.send_back_title')"
                        :confirm-body="__('supplier_invoices.ui.dialogs.send_back_body', ['name' => $invoice->matcher?->name ?? __('supplier_invoices.ui.dialogs.purchase_manager')])"
                        :confirm-label="__('supplier_invoices.ui.actions.send_back_confirm')" :confirm-busy="__('crm.confirm.working')"
                        confirm-reason="required" :confirm-reason-label="__('supplier_invoices.ui.dialogs.comment')" />
@endif

@if ($status === \App\Enums\SupplierInvoiceStatus::Approved && $user->can('reopen', $invoice))
    @php($reopenRefusal = $rejectRefusal ?? (filled($invoice->external_1c_id) ? __('supplier_invoices.errors.reopen_in_1c') : null))
    <x-crm.panel-action icon="undo" :label="__('supplier_invoices.ui.actions.reopen')" data-action="reopen" :disabled="$reopenRefusal !== null" :hint="$reopenRefusal ?? __('supplier_invoices.ui.actions.reopen_hint')"
                        wire-action="reopen" :confirm-title="__('supplier_invoices.ui.dialogs.reopen_title', ['number' => $invoice->number])" :confirm-body="__('supplier_invoices.ui.dialogs.reopen_body')"
                        :confirm-busy="__('crm.confirm.working')" confirm-reason="required" :confirm-reason-label="__('supplier_invoices.ui.dialogs.reason')" />
@endif

@can('reviewDifferences', $invoice)
    <x-crm.panel-action icon="check" :label="__('supplier_invoices.ui.actions.reviewed')" data-action="reviewed"
                        wire-action="reviewDifferences" :confirm-title="__('supplier_invoices.ui.dialogs.reviewed_title')" :confirm-body="__('supplier_invoices.ui.dialogs.reviewed_body')"
                        :confirm-busy="__('crm.confirm.working')" confirm-reason="required" :confirm-reason-label="__('supplier_invoices.ui.dialogs.comment')" />
@endcan

@if ($user->can('reparse', $invoice) && in_array($invoice->parse_state, [\App\Enums\SupplierInvoiceParseState::Failed, \App\Enums\SupplierInvoiceParseState::NotInvoice, \App\Enums\SupplierInvoiceParseState::Parsed], true) && $invoice->files->isNotEmpty())
    <x-crm.panel-action icon="restore" :label="__('supplier_invoices.ui.actions.reparse')" data-action="reparse" :disabled="$reading" :hint="__('supplier_invoices.ui.actions.reparse_hint')"
                        wire-action="reparse" :confirm-title="__('supplier_invoices.ui.dialogs.reparse_title')" :confirm-body="__('supplier_invoices.ui.dialogs.reparse_body')"
                        :confirm-busy="__('crm.confirm.working')" />
@endif

@can('reject', $invoice)
    <div class="mt-1 border-t border-dashed border-line pt-3">
        <x-crm.panel-action variant="danger" icon="close" :label="__('supplier_invoices.ui.actions.reject')" data-action="reject"
                            :disabled="$rejectRefusal !== null" :hint="$rejectRefusal"
                            x-on:click="$store.confirm.ask({
                                title: {{ $js(__('supplier_invoices.ui.dialogs.reject_title', ['number' => $invoice->number])) }},
                                body: {{ $js(__('supplier_invoices.ui.dialogs.reject_body')) }},
                                selects: [{ name: 'code', label: {{ $js(__('supplier_invoices.ui.dialogs.reject_reason')) }}, value: {{ $js($preselect) }}, options: {{ $js([['value' => '', 'label' => __('supplier_invoices.ui.dialogs.reject_pick')], ...collect(\App\Enums\SupplierInvoiceRejectReason::cases())->map(fn ($case) => ['value' => $case->value, 'label' => $case->label()])->all()]) }} }],
                                warnings: {{ $js(array_values(array_filter([$invoice->isCommitted() ? __('supplier_invoices.ui.dialogs.reject_frees') : null, filled($invoice->external_1c_id) ? __('supplier_invoices.ui.dialogs.reject_in_1c', ['number' => $invoice->external_1c_number ?? $invoice->number]) : null]))) }},
                                reason: 'optional', reasonLabel: {{ $js(__('supplier_invoices.ui.dialogs.reject_text')) }},
                                confirm: {{ $js(__('supplier_invoices.ui.actions.reject_confirm')) }}, busy: {{ $js(__('crm.confirm.working')) }}, tone: 'danger',
                                action: (input) => $wire.reject(input.selects.code, input.reason),
                            })" />
    </div>
@endcan
