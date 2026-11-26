{{--
    Who pays for a service ticket (S14 spec §0.1, C24): Kafolat (green), Pullik (indigo), Ichki (grey). Always text,
    never colour only. Contract is never rendered (R10).
--}}
@props(['billing'])

@php($billing = $billing instanceof \App\Enums\ServiceBilling ? $billing : \App\Enums\ServiceBilling::tryFrom((string) $billing))
@if ($billing !== null && $billing !== \App\Enums\ServiceBilling::Contract)
    <span {{ $attributes->class([
        'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold',
        'bg-[#ecfdf5] text-[#065f46]' => $billing === \App\Enums\ServiceBilling::Warranty,
        'bg-[#eef2ff] text-[#3730a3]' => $billing === \App\Enums\ServiceBilling::Paid,
        'bg-muted-bg text-muted-fg' => $billing === \App\Enums\ServiceBilling::Internal,
    ]) }} data-billing-tag="{{ $billing->value }}">{{ $billing->label() }}</span>
@endif
