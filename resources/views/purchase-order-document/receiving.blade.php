{{-- Receiving sheet of a goods receipt (S12 G36, spec Q13 A): print view, no prices, signature lines. In the PO's language. --}}
@php($doc = \App\Services\Documents\OfferDocument::class)
<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $receipt->number }}</title>
    @include('offer-document.styles')
    <style>
        @page { size: A4; margin: 14mm 13mm 16mm; }
        body { margin: 0; background: #e5e7eb; }
        .sheet { width: 794px; max-width: 100%; box-sizing: border-box; margin: 24px auto; padding: 48px 50px; background: #fff; box-shadow: 0 2px 12px rgba(15, 23, 42, .12); }
        @media print { body { background: #fff; } .sheet { margin: 0; padding: 0; box-shadow: none; width: auto; } }
    </style>
</head>
<body>
<div class="sheet"><div class="ofd">
    {{-- Review m14: a draft / waiting receipt prints with a faint marker so it never looks final. --}}
    @unless ($receipt->isPosted())
        <div class="d-watermark" data-watermark>{{ $receipt->status === \App\Enums\GoodsReceiptStatus::Cancelled ? __('purchasing.document.watermark_cancelled') : ($receipt->isWaiting() ? __('purchasing.document.watermark_not_approved') : __('purchasing.document.watermark_draft')) }}</div>
    @endunless
    <table><tr>
        <td style="width: 46%"><span class="d-brand">{{ $company->brandName() }}</span></td>
        <td class="d-co"><b>{{ $company->get('legal_name') }}</b></td>
    </tr></table>
    <div class="d-rule"></div>
    <div class="d-h1">{{ __('purchasing.document.sheet_title', ['number' => $receipt->number, 'date' => $receipt->received_at?->format('d.m.Y H:i')]) }}</div>
    <div class="d-sub">{{ __('purchasing.document.sheet_po', ['number' => $receipt->purchaseOrder?->number, 'supplier' => $receipt->company?->legal_name]) }}@if ($receipt->supplier_delivery_note) · {{ $receipt->supplier_delivery_note }}@endif</div>
    <table class="d-lines" style="margin-top: 12px">
        <thead><tr>
            <th style="width: 5%">№</th><th>{{ __('purchasing.document.product') }}</th>
            <th class="num">{{ __('purchasing.fields.received') }}</th><th class="num">{{ __('purchasing.fields.rejected') }}</th><th>{{ __('purchasing.gr.serials') }}</th>
        </tr></thead>
        <tbody>
            @foreach ($receipt->items->sortBy('line_no') as $item)
                <tr>
                    <td>{{ $item->line_no }}</td>
                    <td>{{ $item->purchaseOrderItem?->name }}<br><span style="color: #6b7280; font-size: 9px">{{ $item->purchaseOrderItem?->sku }}</span></td>
                    <td class="num">{{ $doc::quantity($item->qty_received) }} {{ \App\Models\Product::unitLabel($item->purchaseOrderItem?->unit) }}</td>
                    <td class="num">{{ $doc::quantity($item->qty_rejected) }}@if ($item->reject_reason_code)<br>{{ $item->reject_reason_code->label() }}@endif</td>
                    <td style="font-size: 9px">{{ implode(', ', $item->serialList()) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <table class="d-sign" style="margin-top: 30px"><tr>
        <td style="width: 50%; padding-right: 16px"><div class="d-lbl">{{ __('purchasing.document.received_by') }}</div><div style="border-bottom: 1px solid #9ca3af; height: 36px"></div><div style="margin-top: 4px">{{ $receipt->receiver?->name }}</div></td>
        <td style="width: 50%; padding-left: 16px"><div class="d-lbl">{{ __('purchasing.document.handed_by') }}</div><div style="border-bottom: 1px solid #9ca3af; height: 36px"></div></td>
    </tr></table>
</div></div>
<script>window.addEventListener('load', () => window.print());</script>
</body>
</html>
