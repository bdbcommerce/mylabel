{{-- A whole-sum UZS amount with non-breaking thousands separators: 45 406 000 soʻm. signed: a negative amount reads "−" with a screen-reader word (S12b §0). --}}
@props(['amount', 'currency' => true, 'signed' => false])

@php($negative = $signed && (float) $amount < 0)
<span {{ $attributes->class('whitespace-nowrap tabular-nums') }}>@if ($negative)<span class="sr-only">{{ __('payments.negative') }} </span>−@endif{{ number_format($negative ? abs((float) $amount) : (float) $amount, 0, ',', "\u{00A0}") }}@if ($currency)<span class="text-ink-soft">&nbsp;{{ __('crm.documents.currency') }}</span>@endif</span>
