<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('service_ui.print.handover_title') }} {{ $ticket->number }}</title>
    @include('service-document.styles')
</head>
<body>
<div class="sheet" data-service-handover>
    @if ($watermark)<div class="watermark">{{ $watermark }}</div>@endif
    @include('service-document.header', ['title' => __('service_ui.print.handover_title')])
    <div class="grid">
        <div>
            <div class="label">{{ __('service_ui.fields.client') }}</div>
            <strong>{{ $ticket->company?->legal_name ?? $ticket->company?->displayName() }}</strong><br>
            @if ($ticket->contact){{ $ticket->contact->name }}@endif
        </div>
        <div>
            <div class="label">{{ __('service_ui.strip.unit') }}</div>
            <strong>{{ $ticket->equipment?->displayName() ?? '—' }}</strong><br>
            @if ($ticket->equipment)<span class="muted">S/N {{ $ticket->equipment->serial_number }}</span>@endif
        </div>
    </div>
    <div class="box"><span class="label">{{ __('service_ui.fields.resolution') }}</span><br><strong>{{ $ticket->resolution?->label($ticket->type) ?? '—' }}</strong><br>{{ $ticket->diagnosis }}</div>

    @if ($lines !== [])
        <table class="lines">
            <thead><tr><th>№</th><th>SKU</th><th>{{ __('deliveries.note.name') }}</th><th>{{ __('deliveries.note.unit') }}</th><th>{{ __('service_ui.print.qty') }}</th>@if ($showPrices)<th>{{ __('service_ui.print.price') }}</th><th>{{ __('service_ui.print.amount') }}</th>@endif</tr></thead>
            <tbody>
                @foreach ($lines as $index => $line)
                    <tr>
                        <td>{{ $index + 1 }}</td><td>{{ $line['sku'] }}</td><td>{{ $line['name'] }}@if ($line['free'] && $showPrices) <span class="muted">({{ __('service_ui.print.free') }})</span>@endif</td><td>{{ $line['unit'] }}</td><td class="num">{{ $line['qty'] }}</td>
                        @if ($showPrices)<td class="num">{{ $line['price'] ?? '—' }}</td><td class="num">{{ $line['total'] ?? '—' }}</td>@endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if ($showPrices && $total)
        <p style="text-align:right"><strong>{{ __('service_ui.print.client_pays') }}: {{ $total }} {{ __('crm.documents.currency') }}</strong> <span class="muted">({{ __('service_ui.print.vat_included') }})</span></p>
        <p class="muted">{{ __('service_ui.print.invoice_separately') }}</p>
    @else
        <p class="muted">{{ $ticket->billing === \App\Enums\ServiceBilling::Warranty ? __('service_ui.print.warranty_free') : __('service_ui.print.no_charge') }}</p>
    @endif
    <p>{{ __('service_ui.print.returned_with', ['items' => $ticket->accessories ?: '—']) }}</p>

    <div class="signs">
        <div><strong>{{ __('service_ui.print.handed_by') }}</strong><div class="label" style="margin-top:6px">{{ __('deliveries.note.full_name') }}</div><div class="line"></div><div class="label">{{ __('deliveries.note.signature') }}</div><div class="line"></div></div>
        <div><strong>{{ __('service_ui.print.received_by_client') }}</strong><div class="label" style="margin-top:6px">{{ __('deliveries.note.full_name') }}</div><div class="line">{{ $ticket->handed_over_to }}</div><div class="label">{{ __('deliveries.note.signature') }}</div><div class="line"></div></div>
    </div>
</div>
</body>
</html>
