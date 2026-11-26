<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('service_ui.print.receipt_title') }} {{ $ticket->number }}</title>
    @include('service-document.styles')
</head>
<body>
<div class="sheet" data-service-receipt>
    @if ($watermark)<div class="watermark">{{ $watermark }}</div>@endif
    @include('service-document.receipt-copy', ['copy' => __('service_ui.print.copy_client')])
    <div class="cut">- - - {{ __('service_ui.print.cut') }} - - -</div>
    @include('service-document.receipt-copy', ['copy' => __('service_ui.print.copy_workshop')])
</div>
</body>
</html>
