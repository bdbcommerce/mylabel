<?php

namespace App\Services\Documents;

use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Services\Settings\CompanyDetails;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

/**
 * The PO for the supplier (S12 G35) and the receiving sheet (G36): plain layout with Company details + logo (no offer
 * templates), in the PO's language. PO: lines with price incl. VAT, VAT per line, totals, expected date, delivery
 * address = warehouse, supplier ref; no internal note, no contract line; watermark "Not approved" for draft / pending
 * and "Cancelled" when cancelled; "Page N of M". Receiving sheet: no prices, signature lines.
 */
class PurchaseOrderDocument
{
    public static function inLanguage(PurchaseOrder $purchaseOrder, Closure $render): mixed
    {
        $previous = App::getLocale();
        App::setLocale($purchaseOrder->language ?: 'uz');

        try {
            return $render();
        } finally {
            App::setLocale($previous);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function data(PurchaseOrder $purchaseOrder, bool $forPdf = false): array
    {
        $purchaseOrder->loadMissing(['items', 'company' => fn ($query) => $query->withTrashed(), 'warehouse']);
        $company = CompanyDetails::current();
        $vatByRate = $purchaseOrder->items->groupBy(fn ($item): string => (string) (float) $item->vat_rate)
            ->map(fn ($lines): float => (float) $lines->sum(fn ($item): float => (float) $item->vat_amount))
            ->filter(fn (float $vat, string $rate): bool => (float) $rate > 0)->sortKeys();

        return [
            'purchaseOrder' => $purchaseOrder,
            'company' => $company,
            'supplier' => $purchaseOrder->company,
            'items' => $purchaseOrder->items,
            'vatByRate' => $vatByRate,
            'locale' => $purchaseOrder->language ?: 'uz',
            'date' => ($purchaseOrder->approved_at ?? $purchaseOrder->created_at)?->format('d.m.Y'),
            'logo' => OfferDocument::image($company->get('logo_path'), $forPdf),
            'watermark' => match ($purchaseOrder->status) {
                PurchaseOrderStatus::Cancelled => __('purchasing.document.watermark_cancelled'),
                PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval => __('purchasing.document.watermark_not_approved'),
                default => null,
            },
            'forPdf' => $forPdf,
        ];
    }

    public static function pdf(PurchaseOrder $purchaseOrder): Response
    {
        $pdf = self::inLanguage($purchaseOrder, function () use ($purchaseOrder): string {
            $pdf = Pdf::setOption(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isPhpEnabled' => false, 'isFontSubsettingEnabled' => true])
                ->loadView('purchase-order-document.pdf', self::data($purchaseOrder, forPdf: true))
                ->setPaper('a4');

            $pdf->render();
            $dompdf = $pdf->getDomPDF();
            $canvas = $dompdf->getCanvas();
            $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
            $text = OfferDocument::pageCounterText();
            $width = $dompdf->getFontMetrics()->getTextWidth(strtr($text, ['{PAGE_COUNT}' => '99', '{PAGE_NUM}' => '99']), $font, 6.4);
            $canvas->page_text($canvas->get_width() - 13 * 72 / 25.4 - $width, $canvas->get_height() - 15.5, $text, $font, 6.4, [0.42, 0.447, 0.502]);

            return $pdf->output();
        });

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$purchaseOrder->number.'.pdf"',
        ]);
    }

    /**
     * The receiving sheet of a receipt (no prices), in the PO's language.
     *
     * @return array<string, mixed>
     */
    public static function sheetData(GoodsReceipt $receipt): array
    {
        $receipt->loadMissing(['items.purchaseOrderItem', 'purchaseOrder', 'company' => fn ($query) => $query->withTrashed(), 'warehouse', 'receiver']);

        return [
            'receipt' => $receipt,
            'company' => CompanyDetails::current(),
            'locale' => $receipt->purchaseOrder?->language ?: 'uz',
        ];
    }
}
