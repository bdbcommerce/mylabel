<?php

namespace App\Services\Documents;

use App\Enums\AddressType;
use App\Enums\ClientInvoiceStatus;
use App\Models\ClientInvoice;
use App\Models\OfferTemplate;
use App\Services\Settings\CompanyDetails;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

/**
 * The customer-facing invoice (S11 spec §3.4, Q1): A4 portrait, in the invoice's (= the order's) language, titled
 * "TOʻLOV UCHUN HISOB" / "СЧЁТ НА ОПЛАТУ" / "INVOICE". Our company and bank details as snapshotted on issue; number,
 * issue date and due date; the buyer (name, STIR, legal address); the basis (contract line, order, the delivery it
 * bills or "Services: order …"); lines with SKU (template toggle), name, unit, qty, price and amount incl. VAT and
 * the VAT rate + amount per line (the template's VAT display setting does not apply); totals excl. VAT, VAT, total;
 * signatures Director / Chief accountant; "Page N of M". The look (accent, logo, SKU column) follows the order's
 * template (OrderDocument::template()), else Company details. Watermark only when cancelled. Never: the internal
 * note, price type, paid / remaining, ids, 1C state. No PDF for drafts (they have no number).
 */
class InvoiceDocument
{
    /**
     * @template T
     *
     * @param  Closure(): T  $render
     * @return T
     */
    public static function inLanguage(ClientInvoice $invoice, Closure $render): mixed
    {
        $previous = App::getLocale();
        App::setLocale($invoice->language ?: ($invoice->order?->language ?: 'uz'));

        try {
            return $render();
        } finally {
            App::setLocale($previous);
        }
    }

    /**
     * View data for the document. Call inside inLanguage().
     *
     * @return array<string, mixed>
     */
    public static function data(ClientInvoice $invoice, bool $forPdf = false): array
    {
        $invoice->loadMissing(['items', 'company.addresses', 'order.offer.template', 'order.salesContract', 'delivery', 'salesContract']);
        $template = $invoice->order === null ? OfferTemplate::defaultTemplate() : OrderDocument::template($invoice->order);
        $current = CompanyDetails::current();
        $snapshot = is_array($invoice->bank_details) ? array_filter($invoice->bank_details, fn ($value): bool => filled($value)) : [];
        $company = new CompanyDetails([...$current->values, ...$snapshot]);
        $contract = $invoice->salesContract ?? $invoice->order?->salesContract;
        $items = $invoice->items;
        $legalAddress = $invoice->company?->addresses->firstWhere('type', AddressType::Legal)?->address;

        $vatByRate = $items->groupBy(fn ($item): string => (string) (float) $item->vat_rate)
            ->map(fn ($lines): float => (float) $lines->sum(fn ($item): float => (float) $item->vat_amount))
            ->filter(fn (float $vat, string $rate): bool => (float) $rate > 0)
            ->sortKeys();

        return [
            'invoice' => $invoice,
            'accent' => $template?->accent() ?? OfferTemplate::DEFAULT_ACCENT,
            'showSku' => $template === null || $template->showsColumn('sku'),
            'locale' => App::getLocale(),
            'company' => $company,
            'items' => $items,
            'vatByRate' => $vatByRate,
            'date' => $invoice->issued_at?->format('d.m.Y'),
            'dueDate' => $invoice->due_date?->format('d.m.Y'),
            'contractLine' => $contract === null ? null : __('order_document.contract_line', ['number' => $contract->number, 'date' => $contract->contract_date->format('d.m.Y')]),
            'orderLine' => $invoice->order === null ? null : __('invoice_document.order_line', ['number' => $invoice->order->number]),
            'basisLine' => $invoice->delivery !== null
                ? __('invoice_document.delivery_line', ['number' => $invoice->delivery->number, 'date' => $invoice->delivery->delivered_at?->format('d.m.Y') ?? '—'])
                : ($invoice->order === null ? null : __('invoice_document.services_line', ['number' => $invoice->order->number])),
            'client' => $invoice->company,
            'clientAddress' => $legalAddress,
            'logo' => OfferDocument::image($template?->logo_path ?? $current->get('logo_path'), $forPdf),
            'watermark' => $invoice->status === ClientInvoiceStatus::Cancelled ? __('invoice_document.watermark_cancelled') : null,
            'forPdf' => $forPdf,
        ];
    }

    public static function fileName(ClientInvoice $invoice): string
    {
        return ($invoice->number ?? 'invoice').'.pdf';
    }

    public static function pdf(ClientInvoice $invoice): Response
    {
        $pdf = self::inLanguage($invoice, function () use ($invoice): string {
            $pdf = Pdf::setOption(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isPhpEnabled' => false, 'isFontSubsettingEnabled' => true])
                ->loadView('invoice-document.pdf', self::data($invoice, forPdf: true))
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
            'Content-Disposition' => 'attachment; filename="'.self::fileName($invoice).'"',
        ]);
    }
}
