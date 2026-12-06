@php($syncMode = $syncBadge ?? 'legacy')
{{-- An invoice's badges (spec §0): status, the separate "Overdue · N days" warn badge, and the 1C state from issue on. --}}
<x-crm.badge :tone="$invoice->status->tone()" data-invoice-status="{{ $invoice->status->value }}">{{ $invoice->status->label() }}</x-crm.badge>
@if ($invoice->isOverdue())
    <x-crm.badge tone="warn" data-overdue>{{ __('invoices.overdue_badge', ['days' => trans_choice('invoices.due.days', $invoice->overdueDays(), ['count' => $invoice->overdueDays()])]) }}</x-crm.badge>
@endif
@if (! $invoice->isDraft() && $invoice->sync_state !== null && ! $invoice->needsManualOneCCancel())
    @if ($syncMode === 'legacy')<x-crm.sync-badge :state="$invoice->sync_state" :awaiting-delivery="$invoice->awaitsDeliveryInOneC()" :awaiting-order="$invoice->awaitsOrderInOneC()" />@endif
@endif
{{-- S13b: the current e-document per type (the delivery's wins on its invoice). --}}
<x-crm.e-document-badges :documents="\App\Services\EDocuments\EDocumentDisplay::current($invoice)" />
@if ($syncMode === 'status')
    <x-crm.sync-status :document="$invoice" />
@endif
