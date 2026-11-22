<?php

namespace App\Services\EDocuments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\EDocumentStatus;
use App\Enums\EDocumentType;
use App\Models\ClientInvoice;
use App\Models\Delivery;
use App\Models\EDocument;
use App\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * What the screens show about e-documents (review §4, §5, §7, §8). Badges come from the current document per host and
 * type; a client invoice shows its delivery's documents too, and for a type both have, the delivery's wins (Q7). An
 * order summarises its deliveries and invoices: worst wins (rejected > waiting > signed) with counts. Reads the
 * currentEDocuments relations when eager-loaded (lists), else queries.
 */
class EDocumentDisplay
{
    /**
     * The badge-deciding documents of a delivery or a client invoice, one per type, in type order.
     *
     * @return Collection<int, EDocument>
     */
    public static function current(Model $host): Collection
    {
        $own = self::ownCurrent($host);

        if ($host instanceof ClientInvoice && $host->delivery_id !== null) {
            $delivery = $host->relationLoaded('delivery') ? $host->delivery : Delivery::query()->select(['id'])->find($host->delivery_id);
            $fromDelivery = $delivery !== null ? self::ownCurrent($delivery) : collect();
            $own = $fromDelivery->concat($own->reject(fn (EDocument $document): bool => $fromDelivery->contains('type', $document->type)));
        }

        return $own->sortBy(fn (EDocument $document): int => array_search($document->type, EDocumentType::cases(), true))->values();
    }

    /**
     * An order's summary over its deliveries and invoices: null when none has an e-document.
     *
     * @return array{tone: string, state: string, count: int, total: int, items: list<array{host: string, document: EDocument}>}|null
     */
    public static function orderSummary(Order $order): ?array
    {
        $deliveries = $order->relationLoaded('deliveries') ? $order->deliveries : $order->deliveries()->get(['id', 'order_id', 'number']);
        $invoices = $order->relationLoaded('clientInvoices') ? $order->clientInvoices : $order->clientInvoices()->get(['id', 'order_id', 'number', 'delivery_id', 'status']);
        $items = [];
        $seen = [];

        foreach ([...$deliveries->all(), ...$invoices->all()] as $host) {
            foreach (self::ownCurrent($host) as $document) {
                if (! isset($seen[$document->id])) {
                    $seen[$document->id] = true;
                    $items[] = ['host' => EDocumentLinks::hostLabel($host), 'document' => $document];
                }
            }
        }

        if ($items === []) {
            return null;
        }

        $documents = collect($items)->pluck('document');
        $rejected = $documents->where('status', EDocumentStatus::Rejected)->count();
        $waiting = $documents->where('status', EDocumentStatus::Waiting)->count();

        [$state, $tone, $count] = match (true) {
            $rejected > 0 => ['rejected', 'bad', $rejected],
            $waiting > 0 => ['waiting', 'info', $waiting],
            default => ['signed', 'ok', $documents->count()],
        };

        return ['tone' => $tone, 'state' => $state, 'count' => $count, 'total' => $documents->count(), 'items' => $items];
    }

    /**
     * The e-document total differs from the invoice's by more than 1 soʻm per line (review §5). Info only.
     */
    public static function amountDiffers(EDocument $document, ClientInvoice $invoice): bool
    {
        // A waybill's total isn't an invoice total (QA n3).
        if ($document->total === null || $document->type === EDocumentType::Ttn) {
            return false;
        }

        $lines = max(1, (int) ($invoice->getAttribute('items_count') ?? ($invoice->relationLoaded('items') ? $invoice->items->count() : $invoice->items()->count())));

        return abs((float) $document->total - (float) $invoice->total) > $lines;
    }

    /**
     * The client invoice an e-document's total is compared with: its host invoice, or its delivery's active invoice.
     */
    public static function invoiceFor(EDocument $document): ?ClientInvoice
    {
        $host = $document->linkable;

        return match (true) {
            $host instanceof ClientInvoice => $host,
            $host instanceof Delivery => $host->activeInvoice,
            default => null,
        };
    }

    /**
     * A signed or waiting e-faktura / e-act of a client invoice: the Cancel dialog warns (Q8, never blocks).
     */
    public static function signedFakturaFor(ClientInvoice $invoice): ?EDocument
    {
        $documents = self::current($invoice)->filter(fn (EDocument $document): bool => $document->type !== EDocumentType::Ttn
            && in_array($document->status, [EDocumentStatus::Signed, EDocumentStatus::Waiting], true));

        return $documents->firstWhere('status', EDocumentStatus::Signed) ?? $documents->first();
    }

    /**
     * After the cancel: "annul it at the operator / in 1C" while that e-faktura still stands and no other active invoice
     * of the delivery took it over.
     */
    public static function annulReminderFor(ClientInvoice $invoice): ?EDocument
    {
        if ($invoice->status !== ClientInvoiceStatus::Cancelled) {
            return null;
        }

        if ($invoice->delivery_id !== null && ClientInvoice::query()->where('delivery_id', $invoice->delivery_id)->whereKeyNot($invoice->id)->where('status', '!=', ClientInvoiceStatus::Cancelled)->exists()) {
            return null;
        }

        return self::signedFakturaFor($invoice);
    }

    /**
     * One badge's text: "E-faktura: Mijoz imzoladi · 12.11.2026 14:30".
     */
    public static function badgeText(EDocument $document, bool $withDate = true): string
    {
        $state = $document->isTrackingStopped() ? __('e_documents.badge.stopped', ['days' => EDocumentSync::trackingDays()]) : __("e_documents.badge.{$document->status->value}");
        $at = $withDate ? EDocument::formatTime($document->actionAt(), $document->action_date_only) : null;

        return $document->type->label().': '.$state.($at !== null ? ' · '.$at : '');
    }

    public static function tone(EDocument $document): string
    {
        return $document->isTrackingStopped() ? 'warn' : $document->status->tone();
    }

    /**
     * @return Collection<int, EDocument>
     */
    private static function ownCurrent(Model $host): Collection
    {
        if ($host->relationLoaded('currentEDocuments')) {
            return $host->getRelation('currentEDocuments')->values();
        }

        return EDocument::query()->currentFor($host)->get();
    }
}
