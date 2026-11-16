{{-- CRM "Print": the purchase order alone on a page that opens the browser print dialog. Staff only (auth + policy). --}}
<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $purchaseOrder->number }}</title>
    @include('offer-document.styles')
    <style>
        @page { size: A4; margin: 14mm 13mm 16mm; }
        body { margin: 0; background: #e5e7eb; }
        .sheet { width: 794px; max-width: 100%; box-sizing: border-box; margin: 24px auto; padding: 48px 50px; background: #fff; box-shadow: 0 2px 12px rgba(15, 23, 42, .12); }
        @media print { body { background: #fff; } .sheet { margin: 0; padding: 0; box-shadow: none; width: auto; } }
    </style>
</head>
<body>
    <div class="sheet">@include('purchase-order-document.sheet')</div>
    <script>window.addEventListener('load', () => window.print());</script>
</body>
</html>
