<?php

namespace App\Services\ServiceTickets;

use App\Enums\ServiceTicketStatus;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Services\Documents\OfferDocument;
use App\Services\Settings\CompanyDetails;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

/**
 * The intake receipt and the handover slip (S14 spec screen 11; C12, C13): A4, DejaVu, in the ticket's language, logo
 * + Company details as on the order print. The intake receipt has two copies (client / workshop) split by a cut line,
 * the warranty result in plain words and the Settings → Xizmat texts of that language (a missing text leaves its
 * block out). The handover slip lists the work and the lines, with prices only for paid tickets. A cancelled
 * ticket's receipt carries a watermark. Never: internal notes, user ids, 1C state.
 */
class ServiceTicketDocument
{
    public static function inLanguage(ServiceTicket $ticket, Closure $render): mixed
    {
        $previous = App::getLocale();
        App::setLocale($ticket->language ?: (string) config('crm.default_locale'));

        try {
            return $render();
        } finally {
            App::setLocale($previous);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function data(ServiceTicket $ticket, string $kind, bool $forPdf = false): array
    {
        $ticket->loadMissing(['company', 'contact', 'equipment.product', 'items']);
        $company = CompanyDetails::current();
        $locale = $ticket->language ?: (string) config('crm.default_locale');
        $paid = $ticket->isPaid();

        return [
            'ticket' => $ticket,
            'kind' => $kind,
            'company' => $company,
            'locale' => $locale,
            'date' => ($kind === 'handover' ? ($ticket->handed_over_at ?? $ticket->completed_at ?? now()) : ($ticket->created_at ?? now()))->copy()->setTimezone((string) config('app.timezone'))->format('d.m.Y'),
            'warranty' => TicketView::warrantyResult($ticket->warranty_until_at_intake, $ticket->type)[0],
            'feeText' => ServiceSettings::feeText($locale),
            'storageText' => ServiceSettings::storageText($locale),
            'showPrices' => $paid,
            'lines' => $ticket->items->map(fn (ServiceTicketItem $item): array => [
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => OfferDocument::unit($item->unit),
                'qty' => OfferDocument::quantity((float) $item->qty),
                'price' => $paid && $item->is_billable ? OfferDocument::money((float) $item->unit_price) : null,
                'total' => $paid && $item->is_billable ? OfferDocument::money((float) $item->line_total) : null,
                'free' => ! $item->is_billable,
            ])->values()->all(),
            'total' => $paid ? OfferDocument::money((float) $ticket->total) : null,
            'logo' => OfferDocument::image($company->get('logo_path'), $forPdf),
            'watermark' => $ticket->status === ServiceTicketStatus::Cancelled ? __('service_ui.print.watermark_cancelled') : null,
            'forPdf' => $forPdf,
        ];
    }

    public static function render(ServiceTicket $ticket, string $kind): string
    {
        return self::inLanguage($ticket, fn (): string => view('service-document.'.$kind, self::data($ticket, $kind))->render());
    }

    public static function pdf(ServiceTicket $ticket, string $kind): Response
    {
        $output = self::inLanguage($ticket, fn (): string => Pdf::setOption(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isPhpEnabled' => false, 'isFontSubsettingEnabled' => true])
            ->loadView('service-document.'.$kind, self::data($ticket, $kind, forPdf: true))
            ->setPaper('a4')
            ->output());

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$ticket->number.'-'.$kind.'.pdf"',
        ]);
    }
}
