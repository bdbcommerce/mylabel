@php($syncMode = $syncBadge ?? 'legacy')
{{-- A refund's badges (spec §0): status (requested info, paid ok, cancelled bad) and its 1C state while requested. --}}
<x-crm.badge :tone="$refund->status->tone()" data-refund-status="{{ $refund->status->value }}">{{ $refund->status->label() }}</x-crm.badge>
@if ($refund->status === \App\Enums\RefundStatus::Requested && $refund->sync_state)
    @if ($syncMode === 'legacy')<x-crm.sync-badge :state="$refund->sync_state" />@endif
@endif
@if ($syncMode === 'status')
    <x-crm.sync-status :document="$refund" />
@endif
