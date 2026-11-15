<?php

namespace App\Services\Documents;

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Services\Settings\CompanyDetails;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

/**
 * The delivery note ("Yuk xati", S10 F33, spec §3.9): A4, in the order's language, no prices. Our company details,
 * number and date (completed → completion date; pending → planned date, else created), client and STIR, address
 * and contact, contract "No. N of DD.MM.YYYY", order number, method (+ carrier and tracking), lines (No., SKU,
 * name, unit, shipped, an empty "Accepted" column), serials when recorded, courier instructions, signature blocks
 * (pickup adds the power of attorney). Cancelled deliveries carry a watermark. Never: prices, internal notes,
 * price type, ids, 1C state.
 */
class DeliveryNote
{
    public static function inLanguage(Delivery $delivery, Closure $render): mixed
    {
        $previous = App::getLocale();
        App::setLocale($delivery->order?->language ?: 'uz');

        try {
            return $render();
        } finally {
            App::setLocale($previous);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function data(Delivery $delivery, bool $forPdf = false): array
    {
        $delivery->loadMissing(['order.salesContract', 'company', 'items.orderItem', 'items.serials']);
        $contract = $delivery->order?->salesContract;
        $date = $delivery->delivered_at ?? $delivery->planned_at ?? $delivery->created_at;
        $company = CompanyDetails::current();

        return [
            'delivery' => $delivery,
            'company' => $company,
            'locale' => $delivery->order?->language ?: 'uz',
            'date' => $date?->format('d.m.Y'),
            'client' => $delivery->company,
            'contractLine' => $contract === null ? null : __('order_document.contract_line', ['number' => $contract->number, 'date' => $contract->contract_date->format('d.m.Y')]),
            'isPickup' => $delivery->method === DeliveryMethod::Pickup,
            'lines' => $delivery->items->map(fn (DeliveryItem $item): array => [
                'sku' => $item->orderItem?->sku,
                'name' => (string) $item->orderItem?->name,
                'unit' => OfferDocument::unit($item->orderItem?->unit),
                'qty' => OfferDocument::quantity((float) $item->qty),
                'serials' => $item->serials->pluck('serial')->all(),
            ])->values()->all(),
            'logo' => OfferDocument::image($company->get('logo_path'), $forPdf),
            'watermark' => $delivery->status === DeliveryStatus::Cancelled ? __('deliveries.note.watermark_cancelled') : null,
            'forPdf' => $forPdf,
        ];
    }

    public static function pdf(Delivery $delivery): Response
    {
        $output = self::inLanguage($delivery, fn (): string => Pdf::setOption(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isPhpEnabled' => false, 'isFontSubsettingEnabled' => true])
            ->loadView('delivery-document.note', self::data($delivery, forPdf: true))
            ->setPaper('a4')
            ->output());

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$delivery->number.'.pdf"',
        ]);
    }
}
