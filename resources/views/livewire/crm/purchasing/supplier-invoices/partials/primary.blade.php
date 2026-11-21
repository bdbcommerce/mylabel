{{--
    The state's main command (spec §3.4), used in the panel and in the sticky bar: Confirm match / Send with
    exceptions… (manage, open) or Approve for payment… / Approve anyway… / Approve prepayment… (matched, approvers).
    Disabled with the reason that teaches (blocking check, being read, own invoice). $bar: compact for the sticky bar.
--}}
@php($bar = $bar ?? false)
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
@php($blocking = \App\Services\Documents\SupplierInvoiceMatcher::blocking($checks))
@php($exceptions = \App\Services\Documents\SupplierInvoiceMatcher::exceptions($checks))
@php($messages = fn ($list) => \App\Services\Documents\SupplierInvoiceMatcher::messages($list))
@php($money = fn ($value) => \App\Services\Documents\OfferDocument::money($value).' '.__('crm.documents.currency'))
@php($class = $bar ? '!w-auto' : '')
@php($status = $invoice->status)
@php($barReason = null)
@php($described = $bar ? 'si-bar-reason' : null)

@if ($invoice->isOpen() && $user->can('confirm', $invoice))
    @php($reason = $reading ? __('supplier_invoices.checks.being_read') : ($blocking !== [] ? $messages([$blocking[0]])[0] : null))
    @php($barReason = $reason ?? ($exceptions !== [] ? trans_choice('supplier_invoices.ui.actions.exceptions_left', count($exceptions), ['count' => count($exceptions)]) : null))
    @if ($exceptions === [])
        <x-crm.panel-action variant="primary" icon="check" :label="__('supplier_invoices.ui.actions.confirm_match')" :class="$class" :data-action="$bar ? 'confirm-bar' : 'confirm'"
                            :disabled="$reason !== null" :aria-describedby="$described" :hint="$bar ? null : $reason"
                            wire:click="confirmMatch" wire:loading.attr="disabled" />
    @else
        <x-crm.panel-action variant="primary" icon="send" :label="__('supplier_invoices.ui.actions.send_exceptions')" :class="$class" :data-action="$bar ? 'send-exceptions-bar' : 'send-exceptions'"
                            :disabled="$reason !== null" :aria-describedby="$described" :hint="$bar ? null : ($reason ?? trans_choice('supplier_invoices.ui.actions.exceptions_left', count($exceptions), ['count' => count($exceptions)]))"
                            x-on:click="$store.confirm.ask({
                                title: {{ $js(__('supplier_invoices.ui.dialogs.send_exceptions_title')) }},
                                body: {{ $js(__('supplier_invoices.ui.dialogs.send_exceptions_body')) }},
                                warnings: {{ $js($messages($exceptions)) }},
                                reason: 'required', reasonLabel: {{ $js(__('supplier_invoices.ui.dialogs.comment_for_admin')) }},
                                confirm: {{ $js(__('supplier_invoices.ui.actions.send_to_admin')) }}, busy: {{ $js(__('crm.confirm.working')) }}, tone: 'primary',
                                action: (input) => $wire.confirmMatch(input.reason),
                            })" />
    @endif
@elseif ($status === \App\Enums\SupplierInvoiceStatus::Matched && $user->can('decide', $invoice))
    @php($needsAdmin = $exceptions !== [] || $invoice->is_prepayment)
    @php($own = $invoice->isPreparedBy($user) && ! \App\Policies\PriceAgreementPolicy::isSoleAdmin($user))
    @php($ownHint = $own ? __('supplier_invoices.ui.actions.own_hint', ['name' => \App\Livewire\Crm\Purchasing\PurchaseOrderFacts::otherAdmins($user)]) : null)
    @php($self = \App\Services\Documents\SupplierInvoiceWorkflow::isSelfApproval($invoice, $user))
    @php($summary = [
        [__('supplier_invoices.ui.header.supplier'), $invoice->company?->displayName() ?? '—'],
        [__('supplier_invoices.ui.header.number'), trim(($invoice->supplier_number ?? '—').' · '.$invoice->supplier_date?->format('d.m.Y'), ' ·')],
        [__('supplier_invoices.ui.totals.total'), $money($invoice->total)],
        [__('supplier_invoices.ui.totals.vat'), $money($invoice->vat_total)],
        [__('supplier_invoices.ui.header.due_date'), $invoice->due_date?->format('d.m.Y') ?? '—'],
    ])
    @php($barReason = $ownHint ?? ($blocking !== [] ? $messages([$blocking[0]])[0] : null))
    @if (! $needsAdmin)
        <x-crm.panel-action variant="primary" icon="check" :label="__('supplier_invoices.ui.actions.approve')" :class="$class" :data-action="$bar ? 'approve-bar' : 'approve'"
                            :disabled="$own || $blocking !== []" :aria-describedby="$described" :hint="$bar ? null : ($ownHint ?? ($blocking !== [] ? $messages([$blocking[0]])[0] : ($self ? __('purchasing.po.self_approval_hint') : null)))"
                            x-on:click="$store.confirm.ask({
                                title: {{ $js(__('supplier_invoices.ui.dialogs.approve_title', ['number' => $invoice->number])) }},
                                body: {{ $js(__('supplier_invoices.ui.dialogs.approve_body')) }},
                                summary: {{ $js($summary) }},
                                warnings: {{ $js(array_values(array_filter([$self ? __('purchasing.gr.self_approval_warning') : null]))) }},
                                confirm: {{ $js(__('supplier_invoices.ui.actions.approve_confirm')) }}, busy: {{ $js(__('crm.confirm.working')) }}, tone: 'primary',
                                action: () => $wire.approve(),
                            })" />
    @elseif ($user->can('supplier-invoices.override'))
        @php($bank = in_array('bank_mismatch', array_column($exceptions, 'code'), true))
        <x-crm.panel-action variant="primary" icon="check" :label="$exceptions === [] ? __('supplier_invoices.ui.actions.approve_prepayment') : __('supplier_invoices.ui.actions.approve_anyway')"
                            :class="$class.' !bg-amber-700 hover:!bg-amber-800'" :data-action="$bar ? 'approve-anyway-bar' : 'approve-anyway'"
                            :disabled="$own || $blocking !== []" :aria-describedby="$described" :hint="$bar ? null : ($ownHint ?? ($blocking !== [] ? $messages([$blocking[0]])[0] : null))"
                            x-on:click="$store.confirm.ask({
                                title: {{ $js($exceptions === [] ? __('supplier_invoices.ui.dialogs.prepayment_title', ['number' => $invoice->number]) : __('supplier_invoices.ui.dialogs.anyway_title')) }},
                                body: {{ $js($exceptions === [] ? __('supplier_invoices.ui.dialogs.prepayment_body', ['reason' => $invoice->prepayment_reason ?? '—']) : __('supplier_invoices.ui.dialogs.anyway_body')) }},
                                summary: {{ $js($summary) }},
                                warnings: {{ $js(array_values(array_filter([...$messages($exceptions), $self ? __('purchasing.gr.self_approval_warning') : null]))) }},
                                reason: 'required', reasonLabel: {{ $js(__('supplier_invoices.ui.dialogs.reason')) }},
                                tick: {{ $js($bank ? ['label' => __('supplier_invoices.ui.dialogs.bank_tick')] : null) }},
                                confirm: {{ $js(__('supplier_invoices.ui.actions.approve_anyway_confirm')) }}, busy: {{ $js(__('crm.confirm.working')) }}, tone: 'primary',
                                action: (input) => $wire.approveAnyway(input.reason, !! input.ticked),
                            })" />
    @else
        @php($barReason = $invoice->is_prepayment && $exceptions === [] ? __('supplier_invoices.ui.actions.admin_decides_prepayment') : trans_choice('supplier_invoices.ui.actions.admin_decides', count($exceptions), ['count' => count($exceptions)]))
        @unless ($bar)<p class="px-1 text-[13px] text-warn-fg" data-admin-decides>{{ $barReason }}</p>@endunless
    @endif
@endif
{{-- Design review F1: in the bar the reason is text beside the button (aria-describedby); while the page has unsaved
     changes it says the checks run again on save. --}}
@if ($bar)
    <span id="si-bar-reason" class="order-first mr-auto text-[12.5px] text-warn-fg" data-bar-reason
          x-data="{ dirty: false, reason: {{ $js($barReason ?? '') }}, dirtyText: {{ $js(__('supplier_invoices.ui.actions.unsaved')) }} }"
          x-on:input.window="if ($event.target.closest('[data-guard-scope]')) { dirty = true }" x-on:crm-guard-dirty.window="dirty = true" x-on:crm-guard-clean.window="dirty = false"
          x-text="dirty ? dirtyText : reason">{{ $barReason }}</span>
@endif
