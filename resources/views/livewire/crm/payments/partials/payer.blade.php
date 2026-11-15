{{-- The payer: the company (a link with customers.view when $link), or the payer's name + STIR as 1C sent them (D6). --}}
@if ($payment->company)
    @if ($link && auth()->user()->can('customers.view'))
        <a href="{{ route('crm.clients.show', $payment->company) }}" class="text-primary hover:underline">{{ $payment->company->displayName() }}</a>
    @else
        {{ $payment->company->displayName() }}
    @endif
@else
    <span>{{ $payment->payer_name ?? '—' }}</span>@if ($payment->payer_tax_id)<span class="block text-xs text-ink-soft">{{ __('invoices.fields.tax_id') }} {{ $payment->payer_tax_id }}</span>@endif
@endif
