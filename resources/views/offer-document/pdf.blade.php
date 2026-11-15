{{-- dompdf wrapper: A4, DejaVu Sans (Cyrillic, Uzbek oʻ gʻ), footer fixed on every page. The page counter ("Page 1 of 3")
     is drawn by OfferDocument::pdf() on the canvas after layout (page_text), since the total is only known then. --}}
<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <title>{{ $texts['title'] }} {{ $offer->number }}</title>
    @include('offer-document.styles')
    <style>
        @page { size: A4; margin: 14mm 13mm 18mm; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; }
        .pdf-foot { position: fixed; bottom: -11mm; left: 0; right: 0; font-family: 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #6b7280; border-top: 1px solid #e5e7eb; padding-top: 4px; }
        .pdf-watermark { position: fixed; top: 110mm; left: 0; right: 0; text-align: center; font-family: 'DejaVu Sans', sans-serif; font-size: 64px; font-weight: bold; color: #dc2626; opacity: .12; transform: rotate(-30deg); }
    </style>
</head>
<body>
    @if ($watermark)
        <div class="pdf-watermark">{{ $watermark }}</div>
    @endif
    <div class="pdf-foot">
        <table style="width: 100%; border-collapse: collapse"><tr>
            {{-- Right space kept free for the canvas page counter. --}}
            <td style="padding-right: 32mm">{{ $texts['footer'] }}</td>
        </tr></table>
    </div>
    @include('offer-document.sheet', ['watermark' => null])
</body>
</html>
