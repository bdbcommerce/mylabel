<?php

namespace App\Services\Documents;

use App\Enums\OfferStatus;
use App\Enums\VatDisplay;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Services\Settings\CompanyDetails;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Closure;
use Dompdf\Dompdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;

/**
 * Everything the customer-facing offer document shows (public page, print view, PDF), built from one place so
 * they can't drift apart. Always current: the template's texts and our company details are read live (user,
 * 2026-10-18); only the offer's own lines and totals are as they were sent. Never includes notes, price type,
 * price sources, the agreement, history, stock or internal ids.
 */
class OfferDocument
{
    /**
     * Run $render with the app (translations and Carbon dates) in the offer's language.
     *
     * @template T
     *
     * @param  Closure(): T  $render
     * @return T
     */
    public static function inLanguage(Offer $offer, Closure $render): mixed
    {
        $previous = App::getLocale();
        App::setLocale($offer->language ?: 'uz');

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
    public static function data(Offer $offer, bool $forPdf = false): array
    {
        $offer->loadMissing(['items', 'company', 'contact', 'manager', 'template', 'statusHistory']);
        $locale = $offer->language ?: 'uz';
        $template = $offer->template ?? OfferTemplate::defaultTemplate();
        $company = CompanyDetails::current();
        $items = $offer->items;

        $texts = collect(OfferTemplate::TEXT_FIELDS)->mapWithKeys(fn (string $field): array => [$field => $template?->text($locale, $field)])->all();
        $texts['title'] ??= __('offer_document.default_title');

        $gross = $items->sum(fn ($item): float => round((float) $item->qty * (float) $item->unit_price));
        $vatByRate = $items->groupBy(fn ($item): string => (string) (float) $item->vat_rate)
            ->map(fn ($lines): float => (float) $lines->sum(fn ($item): float => (float) $item->vat_amount))
            ->filter(fn (float $vat, string $rate): bool => (float) $rate > 0)
            ->sortKeys();

        $sentAt = $offer->statusHistory->first(fn ($entry): bool => $entry->event === null && $entry->to_status === OfferStatus::Sent->value)?->created_at;
        $manager = $offer->manager;
        $columns = collect(OfferTemplate::COLUMNS)->mapWithKeys(fn (bool $default, string $column): array => [$column => $template?->showsColumn($column) ?? $default])->all();
        $priceVat = $template?->vatDisplay('price_vat') ?? VatDisplay::Incl;
        $amountVat = $template?->vatDisplay('amount_vat') ?? VatDisplay::Incl;

        return [
            'offer' => $offer,
            'locale' => $locale,
            'template' => $template,
            'texts' => $texts,
            'accent' => $template?->accent() ?? OfferTemplate::DEFAULT_ACCENT,
            'columns' => $columns,
            'priceVat' => $priceVat,
            'amountVat' => $amountVat,
            'lineColumns' => self::lineColumns($columns, $priceVat, $amountVat, showDiscount: $columns['discount']),
            'signatory' => $template?->signatory_name,
            'company' => $company,
            'items' => $items,
            // S11b: line images only when the template's "Mahsulot rasmlari" tick is on (PNG data: URIs in the PDF).
            'lineImages' => $columns['images'] ? LineImages::for($items, $forPdf) : [],
            'total' => (float) $offer->total,
            'gross' => (float) $gross,
            'discount' => max(0.0, (float) $gross - (float) $offer->total),
            'vatByRate' => $vatByRate,
            'date' => self::date($sentAt ?? $offer->created_at),
            'validUntil' => self::date($offer->valid_until),
            'client' => $offer->company,
            'contact' => $offer->contact,
            'managerName' => $manager?->name,
            'managerPhone' => $manager?->clientFacingPhone() ?? $company->phoneDigits(),
            'managerEmail' => $manager?->email,
            'logo' => self::image($template?->logo_path ?? $company->get('logo_path'), $forPdf),
            'signature' => self::image($template?->signature_path, $forPdf),
            'stamp' => self::image($template?->stamp_path, $forPdf),
            'watermark' => match ($offer->status) {
                OfferStatus::Draft => __('offer_document.watermark.draft'),
                OfferStatus::Rejected => __('offer_document.watermark.rejected'),
                OfferStatus::Expired => __('offer_document.watermark.expired'),
                default => null,
            },
            'forPdf' => $forPdf,
        ];
    }

    /**
     * The line table columns in print order: #, image (S11b, when ticked), SKU, name, unit, qty, price (excl. then incl.
     * VAT), discount, amount (excl. then incl. VAT), the VAT amount. "price" and "sum" are the incl. VAT columns.
     *
     * @param  array<string, bool>  $columns  the template toggles (sku, unit, vat, images)
     * @return list<string>
     */
    public static function lineColumns(array $columns, VatDisplay $priceVat, VatDisplay $amountVat, bool $showDiscount): array
    {
        return array_values(array_filter([
            'n',
            ($columns['images'] ?? false) ? 'image' : null,
            ($columns['sku'] ?? false) ? 'sku' : null,
            'name',
            ($columns['unit'] ?? false) ? 'unit' : null,
            'qty',
            $priceVat->showsExcl() ? 'price_excl' : null,
            $priceVat->showsIncl() ? 'price' : null,
            $showDiscount ? 'discount' : null,
            $amountVat->showsExcl() ? 'sum_excl' : null,
            $amountVat->showsIncl() ? 'sum' : null,
            ($columns['vat'] ?? false) ? 'vat' : null,
        ]));
    }

    /**
     * The PDF download (dompdf, A4, DejaVu Sans, nothing fetched remotely), named after the offer number.
     */
    public static function pdf(Offer $offer): Response
    {
        $pdf = self::inLanguage($offer, function () use ($offer): string {
            $pdf = Pdf::setOption(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isPhpEnabled' => false, 'isFontSubsettingEnabled' => true])
                ->loadView('offer-document.pdf', self::data($offer, forPdf: true))
                ->setPaper('a4');

            $pdf->render();
            self::drawPageCounter($pdf->getDomPDF());

            return $pdf->output();
        });

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.self::fileName($offer).'"',
        ]);
    }

    /**
     * "Page 1 of 3" in the current (offer) language, right-aligned in the footer of every page. dompdf replaces
     * {PAGE_NUM}/{PAGE_COUNT} per page once the page count is known; CSS counter(pages) isn't reliable there.
     */
    private static function drawPageCounter(Dompdf $dompdf): void
    {
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $size = 6.4; // 8.5px, the footer's font size
        $text = self::pageCounterText();
        // Width measured with two-digit numbers, so the label never runs past the right margin.
        $width = $dompdf->getFontMetrics()->getTextWidth(strtr($text, ['{PAGE_COUNT}' => '99', '{PAGE_NUM}' => '99']), $font, $size);
        $rightMargin = 13 * 72 / 25.4;

        $canvas->page_text(
            $canvas->get_width() - $rightMargin - $width,
            $canvas->get_height() - 15.5, // the footer row, 7 mm above the bottom edge
            $text,
            $font,
            $size,
            [0.42, 0.447, 0.502], // #6b7280
        );
    }

    /**
     * The page counter label with dompdf's placeholders, in the current language. strtr() replaces the longest key
     * first, so ":page" never eats the start of ":pages" (the old "Page 1 of 1s" bug).
     */
    public static function pageCounterText(): string
    {
        return strtr(__('offer_document.page'), [':pages' => '{PAGE_COUNT}', ':page' => '{PAGE_NUM}']);
    }

    public static function date(?CarbonInterface $date): ?string
    {
        return $date === null ? null : self::sentenceDate($date, __('offer_document.date_format'));
    }

    /**
     * A date for use inside a sentence (and on the customer document) in the current language. Uzbek writes month
     * names in lowercase there ("2026-yil 15-oktabr", "15-oktabrgacha"); Carbon's uz_Latn capitalises them, which
     * stays as is for standalone dates in CRM lists.
     */
    public static function sentenceDate(CarbonInterface $date, string $format = 'j M Y'): string
    {
        $formatted = $date->translatedFormat($format);

        return App::getLocale() === 'uz' ? mb_strtolower($formatted) : $formatted;
    }

    public static function money(float|int|string|null $amount): string
    {
        return number_format((float) $amount, 0, ',', "\u{202F}");
    }

    public static function quantity(float|int|string $qty): string
    {
        return rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.');
    }

    public static function unit(?string $unit): string
    {
        if ($unit === null || $unit === '') {
            return '';
        }

        return trans()->has("offer_document.units.{$unit}") ? __("offer_document.units.{$unit}") : $unit;
    }

    public static function fileName(Offer $offer): string
    {
        return $offer->number.'.pdf';
    }

    /**
     * An uploaded image (public disk): a data URI for dompdf (no remote fetching), else its public URL.
     */
    public static function image(?string $path, bool $forPdf): ?string
    {
        if ($path === null || $path === '' || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        if (! $forPdf) {
            return Storage::disk('public')->url($path);
        }

        $mime = Storage::disk('public')->mimeType($path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode(Storage::disk('public')->get($path));
    }
}
