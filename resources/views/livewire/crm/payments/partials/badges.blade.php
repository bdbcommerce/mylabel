{{-- A payment's badges (spec §0): status, then its review flag (unknown payer included). --}}
<x-crm.badge :tone="$payment->status->tone()">{{ $payment->status->label() }}</x-crm.badge>
@if ($payment->review_flag)
    <x-crm.badge :tone="$payment->review_flag->tone()" data-flag="{{ $payment->review_flag->value }}">{{ $payment->review_flag->label() }}</x-crm.badge>
@endif
