{{-- A whole-sum UZS amount with non-breaking thousands separators: 45 406 000 soʻm. --}}
@props(['amount', 'currency' => true])

<span {{ $attributes->class('whitespace-nowrap tabular-nums') }}>{{ number_format((float) $amount, 0, ',', "\u{00A0}") }}@if ($currency)<span class="text-ink-soft">&nbsp;{{ __('crm.documents.currency') }}</span>@endif</span>
