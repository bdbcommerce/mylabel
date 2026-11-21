@php($codes = array_column($checks, 'code'))
@php($rejectReason = $invoice->status === \App\Enums\SupplierInvoiceStatus::Rejected ? ($invoice->reject_reason_text ?? $invoice->reject_reason_code?->label()) : null)
@php($failedCount = count($checks))
<div @if ($reading) wire:poll.5s @endif
     x-on:si-line-closed.window="setTimeout(() => document.getElementById('si-line-btn-' + $event.detail.index)?.focus(), 60)"
     @if ($editing) data-guard-scope x-on:keydown.window.prevent.ctrl.s="$wire.save()" x-on:keydown.window.prevent.meta.s="$wire.save()" @endif>
    @if ($editing)
        <x-crm.unsaved-guard track-input sticky :title="__('purchasing.form.guard_title')" :body="__('purchasing.form.guard_body')"
                             :confirm="__('purchasing.form.guard_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
    @endif

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.supplier-invoices') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.supplier-invoices') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $invoice->number }}</span>
    </nav>

    <div aria-live="polite">
        @if ($notice)
            <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice }}@if ($invoice->isOpen() && $failedCount > 0) · {{ trans_choice('supplier_invoices.ui.checks.failed', $failedCount, ['count' => $failedCount]) }}@endif</div>
        @endif
    </div>
    @php($pageErrors = collect($errors->getMessages())->reject(fn ($messages, $key) => str_starts_with($key, 'draft')))
    @if ($pageErrors->isNotEmpty())
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" x-data x-init="$el.focus()" data-error-summary>
            <ul class="list-disc pl-5 [overflow-wrap:anywhere]">
                @foreach ($pageErrors as $key => $messages)
                    <li>{{ $messages[0] }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Special states (spec screen 11, addendum §9.6). --}}
    @if ($reading)
        <div class="mb-4 rounded-[11px] border border-blue-200 bg-info-bg px-4 py-3 text-sm text-info-fg" role="status" data-alert="reading">⏳ <b>{{ __('supplier_invoices.ui.flags.reading') }}</b> {{ __('supplier_invoices.ui.alerts.reading') }}</div>
    @elseif ($invoice->isOpen() && $invoice->parse_state === \App\Enums\SupplierInvoiceParseState::Failed)
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-alert="parse-failed">⚠ <b>{{ __('supplier_invoices.ui.flags.parse_failed') }}</b> {{ __('supplier_invoices.ui.alerts.parse_failed') }}</div>
    @elseif ($invoice->isOpen() && in_array('not_invoice', $codes, true))
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-alert="not-invoice">⚠ {{ __('supplier_invoices.checks.not_invoice') }}. {{ __('supplier_invoices.ui.alerts.not_invoice') }}</div>
    @endif
    @if (in_array('foreign_currency', $codes, true))
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-alert="currency">⚠ {{ __('supplier_invoices.ui.alerts.currency', ['currency' => $invoice->currency]) }}</div>
    @endif
    @if (in_array('duplicate', $codes, true) && $invoice->duplicateOf)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" data-alert="duplicate">
            ⚠ {{ __('supplier_invoices.ui.alerts.duplicate', ['number' => $invoice->duplicateOf->number]) }}
            <a href="{{ route('crm.supplier-invoices.show', $invoice->duplicateOf) }}" class="font-semibold underline">{{ __('supplier_invoices.ui.alerts.open', ['number' => $invoice->duplicateOf->number]) }}</a>
        </div>
    @endif
    @if ($invoice->status === \App\Enums\SupplierInvoiceStatus::Matched && $invoice->has_exceptions && $invoice->exceptions_comment)
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-alert="exceptions-comment">⚠ {{ __('supplier_invoices.ui.alerts.exceptions_comment', ['name' => $invoice->matcher?->name ?? '—']) }} «{{ $invoice->exceptions_comment }}»</div>
    @endif
    @if ($invoice->is_prepayment && $invoice->awaitsGoods())
        <div class="mb-4 rounded-[11px] border border-blue-200 bg-info-bg px-4 py-3 text-sm text-info-fg" data-alert="awaits-goods">ℹ {{ __('supplier_invoices.ui.alerts.awaits_goods') }}</div>
    @endif
    @if (filled($invoice->goods_mismatch))
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" data-alert="goods-mismatch">
            ⚠ <b>{{ __('supplier_invoices.ui.alerts.goods_mismatch') }}</b>
            <ul class="mt-1 list-disc pl-5">
                @foreach ((array) $invoice->goods_mismatch as $short)
                    <li>{{ __('supplier_invoices.ui.alerts.goods_mismatch_line', ['line' => $short['line'] ?? '?', 'invoiced' => \App\Services\Documents\OfferDocument::quantity($short['invoiced'] ?? 0), 'received' => \App\Services\Documents\OfferDocument::quantity($short['received'] ?? 0)]) }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if ($rejectReason !== null)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" data-alert="rejected">
            <b>{{ __('supplier_invoices.ui.alerts.rejected') }}</b> {{ $rejectReason }}
            @if ($invoice->needsManualOneCCancel())<span class="mt-1 block font-semibold" data-manual-1c>{{ __('supplier_invoices.ui.alerts.cancel_in_1c', ['number' => $invoice->external_1c_number ?? $invoice->number]) }}</span>@endif
        </div>
    @endif

    <x-crm.document-page storage-key="crm-si-panel-open">
        <x-slot:title><span class="font-mono">{{ $invoice->number }}</span></x-slot:title>
        <x-slot:badges>@include('livewire.crm.purchasing.supplier-invoices.partials.flags')</x-slot:badges>
        <x-slot:total>
            <span class="text-[13px] font-semibold tabular-nums" data-bar-total>{{ $invoice->isUzs() ? \App\Services\Documents\OfferDocument::money($invoice->total).' '.__('crm.documents.currency') : $invoice->currency.' '.number_format((float) $invoice->total, 2, ',', ' ') }}</span>
        </x-slot:total>

        <x-slot:actions>
            @include('livewire.crm.purchasing.supplier-invoices.partials.actions')
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.purchasing.supplier-invoices.partials.sections')
        </x-slot:sections>

        <div class="@container min-w-0" x-data="{ tab: 'data' }">
            <div role="tablist" aria-label="{{ __('supplier_invoices.ui.split.label') }}" class="mb-3 grid grid-cols-2 gap-1 rounded-[11px] bg-muted-bg p-1 @[55rem]:hidden"
                 x-on:keydown.right.prevent="tab = 'data'; $nextTick(() => $refs.tabData.focus())" x-on:keydown.left.prevent="tab = 'file'; $nextTick(() => $refs.tabFile.focus())"
                 x-on:keydown.home.prevent="tab = 'file'; $nextTick(() => $refs.tabFile.focus())" x-on:keydown.end.prevent="tab = 'data'; $nextTick(() => $refs.tabData.focus())">
                <button type="button" role="tab" id="si-tab-file" x-ref="tabFile" aria-controls="si-pane-file" x-bind:aria-selected="(tab === 'file').toString()" x-bind:tabindex="tab === 'file' ? 0 : -1" x-on:click="tab = 'file'"
                        x-bind:class="tab === 'file' ? 'bg-white shadow-sm' : ''" class="min-h-11 cursor-pointer rounded-[9px] text-sm font-semibold">{{ __('supplier_invoices.ui.split.file') }}</button>
                <button type="button" role="tab" id="si-tab-data" x-ref="tabData" aria-controls="si-pane-data" x-bind:aria-selected="(tab === 'data').toString()" x-bind:tabindex="tab === 'data' ? 0 : -1" x-on:click="tab = 'data'"
                        x-bind:class="tab === 'data' ? 'bg-white shadow-sm' : ''" class="min-h-11 cursor-pointer rounded-[9px] text-sm font-semibold">{{ __('supplier_invoices.ui.split.data') }}@if ($failedCount > 0) · {{ $failedCount }} ✕@endif</button>
            </div>
            <div class="grid min-w-0 grid-cols-[minmax(0,1fr)] gap-4 @[55rem]:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] @[55rem]:items-start">
                <div id="si-pane-file" role="tabpanel" aria-labelledby="si-tab-file" x-bind:class="tab === 'file' ? '' : 'hidden'" class="min-w-0 @[55rem]:!block @[55rem]:sticky @[55rem]:top-[calc(var(--spacing-topbar)+1rem)]">
                    @include('livewire.crm.purchasing.supplier-invoices.partials.file-viewer')
                </div>
                <div id="si-pane-data" role="tabpanel" aria-labelledby="si-tab-data" x-bind:class="tab === 'data' ? '' : 'hidden'" class="flex min-w-0 flex-col gap-4 @[55rem]:!flex">
                    @if ($invoice->isOpen() || $invoice->status === \App\Enums\SupplierInvoiceStatus::Matched || ($invoice->approved_at && ! $invoice->auto_approved))
                        @include('livewire.crm.purchasing.supplier-invoices.partials.checks')
                    @endif
                    @include('livewire.crm.purchasing.supplier-invoices.partials.header')
                    @include('livewire.crm.purchasing.supplier-invoices.partials.lines')
                </div>
            </div>
        </div>

        @if ($editing || ($invoice->status === \App\Enums\SupplierInvoiceStatus::Matched && $user->can('decide', $invoice)))
            <div class="sticky bottom-0 z-20 -mx-4 mt-2 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border" data-sticky-bar>
                @if ($editing)
                    <button type="button" wire:click="save" wire:loading.attr="disabled" class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:text-[13px]" data-action="save">
                        <x-crm.icon name="save" :size="15" /> {{ __('purchasing.actions.save') }}
                    </button>
                @endif
                @include('livewire.crm.purchasing.supplier-invoices.partials.primary', ['bar' => true])
            </div>
        @endif
    </x-crm.document-page>

    @if ($editLine !== null && $editing)
        @include('livewire.crm.purchasing.supplier-invoices.partials.line-dialog')
    @endif
</div>
