{{--
    An invoice's commands (spec §3.2), shared by the page and the list's quick view ($quick). Draft (admin, finance):
    Issue… (primary, hint "the number is given on issue") · Delete draft… (danger, no reason). Issued / partly paid /
    paid: Print · PDF · Cancel invoice… (danger, reason required; disabled with the reason while active payment
    allocations exist). Cancelled: Print · PDF (watermark). Viewers: Print · PDF from issue on. Commands a role can't
    take are not rendered; each is re-checked on the server (InvoicePanelActions).
--}}
@php($quick = $quick ?? false)
@php($suffix = $quick ? 'q' : 'p')
@php($cancelRefusal = auth()->user()->can('cancel', $invoice) ? \App\Services\Documents\InvoiceWorkflow::allocationRefusal($invoice) : null)
{{-- S13b Q8: a signed (or still waiting) e-faktura never blocks Cancel; the dialog warns and names the annul step. --}}
@php($eFaktura = auth()->user()->can('cancel', $invoice) ? \App\Services\EDocuments\EDocumentDisplay::signedFakturaFor($invoice) : null)
@php($cancelNote = collect([
    $eFaktura ? __('e_documents.cancel_warning.'.$eFaktura->status->value, ['type' => $eFaktura->type->label(), 'number' => $eFaktura->number]) : null,
    filled($invoice->external_1c_id) ? __('invoices.one_c.cancel_by_hand_note') : null,
])->filter()->implode(' '))

@if ($invoice->needsManualOneCCancel())
    <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg" role="note" data-cancel-in-1c>
        <p class="font-semibold">{{ __('invoices.one_c.cancel_by_hand_title') }}</p>
        <p class="mt-0.5">{{ __('invoices.one_c.cancel_by_hand_body', ['number' => $invoice->external_1c_number ?? $invoice->number]) }}</p>
    </div>
@endif

@if ($annul = \App\Services\EDocuments\EDocumentDisplay::annulReminderFor($invoice))
    <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg" role="note" data-annul-e-document>
        <p class="font-semibold">{{ __('e_documents.annul.title') }}</p>
        <p class="mt-0.5">{{ __('e_documents.annul.body_'.$annul->status->value, ['type' => $annul->type->label(), 'number' => $annul->number]) }}</p>
    </div>
@endif

@can('issue', $invoice)
    <x-crm.panel-action variant="primary" icon="check" :label="__('invoices.actions.issue')" data-action="issue"
                        x-on:click="crmIssueInvoice($wire, $el)" wire:loading.attr="disabled" :hint="__('invoices.actions.issue_hint')" />
@endcan

@can('print', $invoice)
    <div class="grid grid-cols-2 gap-2">
        <x-crm.panel-action icon="printer" :label="__('crm.offer_ui.print')" :href="route('crm.invoices.print', $invoice)" target="_blank" rel="noopener" data-action="print" />
        <x-crm.panel-action icon="download" :label="__('crm.offer_ui.pdf')" :href="route('crm.invoices.pdf', $invoice)" data-action="pdf" data-guard-skip />
    </div>
@endcan

@if ($quick && $invoice->isDraft() && auth()->user()->can('update', $invoice))
    <x-crm.panel-action icon="edit" :label="__('invoices.actions.edit_draft')" :href="route('crm.invoices.show', $invoice)" data-action="edit" />
@endif

@can('delete', $invoice)
    <div class="mt-1 border-t border-dashed border-line pt-3">
        <x-crm.panel-action variant="danger" icon="trash" :label="__('invoices.actions.delete')" data-action="delete"
                            wire-action="deleteInvoice"
                            :confirm-title="__('invoices.delete.title')"
                            :confirm-body="$invoice->delivery ? __('invoices.delete.body_delivery', ['delivery' => $invoice->delivery->number]) : __('invoices.delete.body_services')"
                            :confirm-label="__('invoices.delete.confirm')"
                            :confirm-busy="__('crm.confirm.working')" />
    </div>
@endcan

@can('cancel', $invoice)
    <div class="mt-1 border-t border-dashed border-line pt-3">
        @if ($cancelRefusal)
            <x-crm.panel-action variant="danger" icon="close" :label="__('invoices.actions.cancel')" data-action="cancel" disabled aria-describedby="invoice-cancel-blocked-{{ $suffix }}" />
            <p id="invoice-cancel-blocked-{{ $suffix }}" class="mt-1 px-1 text-[12.5px] text-ink-soft" data-cancel-blocked>{{ $cancelRefusal }} {{ __('invoices.cancel.remove_hint') }}</p>
        @else
            <x-crm.panel-action variant="danger" icon="close" :label="__('invoices.actions.cancel')" data-action="cancel"
                                wire-action="cancelInvoice"
                                :confirm-title="__('invoices.cancel.title', ['number' => $invoice->number])"
                                :confirm-body="__('invoices.cancel.body', ['basis' => $invoice->delivery?->number ?? __('invoices.basis.services')])"
                                :confirm-note="$cancelNote !== '' ? $cancelNote : null"
                                :confirm-label="__('invoices.cancel.confirm')"
                                :confirm-busy="__('crm.confirm.working')"
                                confirm-reason="required" :confirm-reason-label="__('invoices.cancel.reason')" />
        @endif
    </div>
@endcan
