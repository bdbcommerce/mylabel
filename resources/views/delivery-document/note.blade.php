<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('deliveries.note.title') }} {{ $delivery->number }}</title>
    <style>
        @page { size: A4; margin: 14mm 13mm 16mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 10.5px; color: #1f2937; margin: 0; background: #fff; }
        .sheet { max-width: 184mm; margin: 0 auto; position: relative; }
        .watermark { position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 64px; font-weight: bold; color: rgba(220, 38, 38, .14); transform: rotate(-24deg); }
        .head { display: table; width: 100%; border-bottom: 1.5px solid #1f2937; padding-bottom: 8px; margin-bottom: 12px; }
        .head > div { display: table-cell; vertical-align: top; }
        .head .right { text-align: right; }
        h1 { font-size: 17px; margin: 0 0 2px; letter-spacing: .02em; }
        .muted { color: #6b7280; }
        .grid { display: table; width: 100%; margin-bottom: 10px; }
        .grid > div { display: table-cell; width: 50%; vertical-align: top; padding-right: 10px; }
        .label { font-size: 9px; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; margin-bottom: 2px; }
        table.lines { width: 100%; border-collapse: collapse; margin: 6px 0 8px; }
        table.lines th, table.lines td { border: 1px solid #9ca3af; padding: 5px 6px; text-align: left; vertical-align: top; }
        table.lines th { background: #f3f4f6; font-size: 9.5px; }
        table.lines td.num { text-align: right; white-space: nowrap; }
        table.lines td.accepted { width: 22mm; }
        .serials { font-family: 'DejaVu Sans Mono', monospace; font-size: 9px; color: #4b5563; }
        .box { border: 1px solid #d1d5db; padding: 6px 8px; margin: 8px 0; }
        .signs { display: table; width: 100%; margin-top: 18px; }
        .signs > div { display: table-cell; width: 50%; padding-right: 14px; vertical-align: top; }
        .line { border-bottom: 1px solid #6b7280; height: 18px; margin-bottom: 3px; }
        .foot { margin-top: 14px; font-size: 9px; color: #6b7280; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
<div class="sheet">
    @if ($watermark)<div class="watermark">{{ $watermark }}</div>@endif

    <div class="head">
        <div>
            <strong>{{ $company->get('legal_name') ?? $company->brandName() }}</strong><br>
            @if ($company->get('tax_id'))<span class="muted">{{ __('deliveries.note.stir') }} {{ $company->get('tax_id') }}</span><br>@endif
            @if ($company->get('address'))<span class="muted">{{ $company->get('address') }}</span><br>@endif
            @if ($company->get('phone'))<span class="muted">{{ \App\Services\Settings\CompanyDetails::formatPhone($company->get('phone')) ?? $company->get('phone') }}</span>@endif
        </div>
        <div class="right">
            <h1>{{ mb_strtoupper(__('deliveries.note.title')) }} № {{ $delivery->number }}</h1>
            <span class="muted">{{ __('deliveries.note.date') }}: {{ $date }}</span>
        </div>
    </div>

    <div class="grid">
        <div>
            <div class="label">{{ __('deliveries.note.recipient') }}</div>
            <strong>{{ $client?->legal_name ?? $client?->displayName() }}</strong><br>
            @if ($client?->tax_id)<span class="muted">{{ __('deliveries.note.stir') }} {{ $client->tax_id }}</span><br>@endif
            @if (! $isPickup && $delivery->address_text){{ $delivery->address_text }}<br>@endif
            @if ($delivery->contact_name || $delivery->contact_phone)<span class="muted">{{ __('deliveries.note.contact') }}: {{ collect([$delivery->contact_name, \App\Services\Settings\CompanyDetails::formatPhone($delivery->contact_phone) ?? $delivery->contact_phone])->filter()->implode(', ') }}</span>@endif
        </div>
        <div>
            <div class="label">{{ __('deliveries.note.basis') }}</div>
            @if ($contractLine){{ $contractLine }}<br>@endif
            {{ __('deliveries.note.order') }} № {{ $delivery->order?->number }}<br>
            {{ __('deliveries.ui.fields.method') }}: {{ $delivery->method->label() }}@if ($delivery->carrier_name) · {{ $delivery->carrier_name }}@endif @if ($delivery->tracking_no) · {{ $delivery->tracking_no }}@endif
        </div>
    </div>

    <table class="lines">
        <thead>
            <tr>
                <th>№</th>
                <th>SKU</th>
                <th>{{ __('deliveries.note.name') }}</th>
                <th>{{ __('deliveries.note.unit') }}</th>
                <th>{{ __('deliveries.ui.columns.shipped') }}</th>
                <th>{{ __('deliveries.ui.columns.accepted') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $index => $line)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $line['sku'] }}</td>
                    <td>{{ $line['name'] }}@if ($line['serials'] !== [])<div class="serials">S/N: {{ implode(', ', $line['serials']) }}</div>@endif</td>
                    <td>{{ $line['unit'] }}</td>
                    <td class="num">{{ $line['qty'] }}</td>
                    <td class="accepted"></td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="muted">{{ trans_choice('deliveries.ui.lines_count', count($lines), ['count' => count($lines)]) }}</div>

    @if ($delivery->courier_instructions)
        <div class="box"><strong>{{ __('deliveries.ui.fields.instructions') }}:</strong> {{ $delivery->courier_instructions }}</div>
    @endif

    <div class="signs">
        <div>
            <strong>{{ __('deliveries.note.handed_over') }}</strong>
            <div class="label" style="margin-top:8px">{{ __('deliveries.note.full_name') }}</div><div class="line"></div>
            <div class="label">{{ __('deliveries.note.signature') }}</div><div class="line"></div>
            <div class="label">{{ __('deliveries.note.date') }}</div><div class="line"></div>
        </div>
        <div>
            <strong>{{ __('deliveries.note.received') }}</strong>
            <div class="label" style="margin-top:8px">{{ __('deliveries.note.full_name') }}</div><div class="line"></div>
            <div class="label">{{ __('deliveries.note.signature') }}</div><div class="line"></div>
            <div class="label">{{ __('deliveries.note.date') }}</div><div class="line"></div>
            @if ($isPickup)<div class="label">{{ __('deliveries.ui.fields.power_of_attorney') }}</div><div class="line"></div>@endif
        </div>
    </div>

    <p class="foot">{{ __('deliveries.note.footer') }}</p>
</div>
</body>
</html>
