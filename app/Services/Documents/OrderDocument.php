<?php

namespace App\Services\Documents;

use App\Enums\OrderStatus;
use App\Models\OfferTemplate;
use App\Models\Order;
use App\Services\Settings\CompanyDetails;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

/**
 * The customer-facing order document (print view and PDF, user 2026-10-21), rendered in the order's own language:
 * our company details, "Order No. … of …" with the sales contract line under it ("Contract No. 7/2026 of
 * 12.02.2026"), supplier/buyer, lines incl. VAT, totals, payment and delivery terms, signature lines. Only cancelled
 * orders carry a watermark. Never printed: the internal note, price sources, price type, stock/backorder flags, 1C
 * ids, the ULID and the cancel reason. Shares the offer document's styles, footer counter and number formats.
 *
 * Look (user, 2026-10-24): the template of the offer the order came from, else the default template, rendered as it
 * currently is. It gives the accent, the logo (else Company details) and the row settings (SKU, unit, discount, VAT
 * column, Price/Amount VAT display). With no template at all the order keeps its original look.
 */
class OrderDocument
{
    /**
     * @template T
     *
     * @param  Closure(): T  $render
     * @return T
     */
    public static function inLanguage(Order $order, Closure $render): mixed
    {
        $previous = App::getLocale();
        App::setLocale($order->language ?: 'uz');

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
    public static function data(Order $order, bool $forPdf = false): array
    {
        $order->loadMissing(['items', 'company', 'contact', 'salesContract', 'deliveryAddress', 'offer.template']);
        $template = self::template($order);
        $company = CompanyDetails::current();
        $items = $order->items;
        $contract = $order->salesContract;

        $gross = $items->sum(fn ($item): float => round((float) $item->qty * (float) $item->unit_price));
        $vatByRate = $items->groupBy(fn ($item): string => (string) (float) $item->vat_rate)
            ->map(fn ($lines): float => (float) $lines->sum(fn ($item): float => (float) $item->vat_amount))
            ->filter(fn (float $vat, string $rate): bool => (float) $rate > 0)
            ->sortKeys();

        $hasDiscount = $items->contains(fn ($item): bool => (float) $item->discount_pct > 0);

        if ($template === null) {
            $showDiscount = $hasDiscount;
            $lineColumns = array_values(array_filter(['n', 'name_sku', 'qty', 'unit', 'price', $showDiscount ? 'discount' : null, 'sum']));
        } else {
            $columns = collect(OfferTemplate::COLUMNS)->mapWithKeys(fn (bool $default, string $column): array => [$column => $template->showsColumn($column)])->all();
            $showDiscount = $columns['discount'] && $hasDiscount;
            $lineColumns = OfferDocument::lineColumns($columns, $template->vatDisplay('price_vat'), $template->vatDisplay('amount_vat'), $showDiscount);
        }

        return [
            'order' => $order,
            'template' => $template,
            'accent' => $template?->accent() ?? OfferTemplate::DEFAULT_ACCENT,
            'lineColumns' => $lineColumns,
            'locale' => $order->language ?: 'uz',
            'company' => $company,
            'items' => $items,
            // S11b: the order print follows the template's "Mahsulot rasmlari" tick.
            'lineImages' => in_array('image', $lineColumns, true) ? LineImages::for($items, $forPdf) : [],
            'total' => (float) $order->total,
            'gross' => (float) $gross,
            'discount' => max(0.0, (float) $gross - (float) $order->total),
            'showDiscount' => $showDiscount,
            'vatByRate' => $vatByRate,
            'date' => $order->created_at?->format('d.m.Y'),
            'contractLine' => $contract === null ? null : __('order_document.contract_line', ['number' => $contract->number, 'date' => $contract->contract_date->format('d.m.Y')]),
            'client' => $order->company,
            'contact' => $order->contact,
            'payment' => match (true) {
                $order->payment_terms_days === null => null,
                $order->payment_terms_days === 0 => __('order_document.prepayment'),
                default => trans_choice('order_document.within_days', $order->payment_terms_days, ['count' => $order->payment_terms_days]),
            },
            'delivery' => $order->deliveryAddress?->address ?? __('order_document.pickup'),
            'logo' => OfferDocument::image($template?->logo_path ?? $company->get('logo_path'), $forPdf),
            'watermark' => $order->status === OrderStatus::Cancelled ? __('order_document.watermark_cancelled') : null,
            'forPdf' => $forPdf,
        ];
    }

    /**
     * The source offer's template (also a hidden or deleted one, as the offer itself shows it), else the default one.
     */
    public static function template(Order $order): ?OfferTemplate
    {
        return $order->offer?->template ?? OfferTemplate::defaultTemplate();
    }

    public static function pdf(Order $order): Response
    {
        $pdf = self::inLanguage($order, function () use ($order): string {
            $pdf = Pdf::setOption(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isPhpEnabled' => false, 'isFontSubsettingEnabled' => true])
                ->loadView('order-document.pdf', self::data($order, forPdf: true))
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
            'Content-Disposition' => 'attachment; filename="'.$order->number.'.pdf"',
        ]);
    }
}
