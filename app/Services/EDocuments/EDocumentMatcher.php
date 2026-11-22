<?php

namespace App\Services\EDocuments;

use App\Enums\EDocumentLinkSource;
use App\Enums\EDocumentStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\EDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Automatic matching (S13b Q7, review §2): the e-document's number against the 1C number of a delivery or a client
 * invoice of the companies with the buyer STIR (several "branch" cards: all of them). e-TTN → deliveries only;
 * e-faktura / e-act → a delivery, else a client invoice (a delivery hit wins). Numbers compare by NumberKey; several
 * hits → the one of the e-document's year; still several (or none) → stays unmatched for the Unmatched list. A host
 * unlinked by hand is never matched again.
 */
class EDocumentMatcher
{
    public function __construct(private EDocumentLinks $links) {}

    public function match(EDocument $document): ?Model
    {
        if ($document->isLinked() || $document->status === EDocumentStatus::Cancelled || blank($document->buyer_tax_id) || $document->number_key === '') {
            return null;
        }

        $companyIds = Company::withTrashed()->where('tax_id', $document->buyer_tax_id)->pluck('id');

        if ($companyIds->isEmpty()) {
            return null;
        }

        $deliveries = $this->deliveryHits($document, $companyIds);
        $host = $this->pick($document, $deliveries);

        // Deliveries hit but none clearly: unmatched (never fall through to an invoice of the same number).
        if ($host === null && $deliveries->isEmpty() && $document->type->linksToInvoices()) {
            $host = $this->pick($document, $this->invoiceHits($document, $companyIds));
        }

        if ($host === null) {
            return null;
        }

        return DB::transaction(function () use ($document, $host): ?Model {
            $locked = EDocument::query()->lockForUpdate()->find($document->id);

            if ($locked === null || $locked->isLinked()) {
                return null;
            }

            $this->links->attach($locked, $host, null, EDocumentLinkSource::Auto);
            $document->refresh();

            return $host;
        });
    }

    /**
     * @param  Collection<int, int>  $companyIds
     * @return Collection<int, Delivery>
     */
    private function deliveryHits(EDocument $document, Collection $companyIds): Collection
    {
        return Delivery::query()
            ->whereIn('company_id', $companyIds)
            ->whereNotNull('external_1c_number')
            ->get(['id', 'number', 'company_id', 'status', 'external_1c_number', 'delivered_at', 'created_at'])
            ->filter(fn (Delivery $delivery): bool => NumberKey::from($delivery->external_1c_number) === $document->number_key && ! $document->blocksHost($delivery))
            ->values();
    }

    /**
     * @param  Collection<int, int>  $companyIds
     * @return Collection<int, ClientInvoice>
     */
    private function invoiceHits(EDocument $document, Collection $companyIds): Collection
    {
        return ClientInvoice::query()
            ->whereIn('company_id', $companyIds)
            ->whereNotNull('external_1c_number')
            ->get(['id', 'number', 'company_id', 'status', 'delivery_id', 'external_1c_number', 'issued_at', 'created_at'])
            ->filter(fn (ClientInvoice $invoice): bool => NumberKey::from($invoice->external_1c_number) === $document->number_key && ! $document->blocksHost($invoice))
            ->values();
    }

    /**
     * One hit = it; several = the one whose document year is the e-document's year (1C numbers restart yearly).
     *
     * @param  Collection<int, Delivery|ClientInvoice>  $hits
     */
    private function pick(EDocument $document, Collection $hits): ?Model
    {
        if ($hits->count() === 1) {
            return $hits->first();
        }

        $year = ($document->document_date ?? $document->sent_at)?->year;

        if ($hits->isEmpty() || $year === null) {
            return null;
        }

        $sameYear = $hits->filter(fn (Model $host): bool => ($host instanceof Delivery ? ($host->delivered_at ?? $host->created_at) : ($host->issued_at ?? $host->created_at))?->year === $year);

        return $sameYear->count() === 1 ? $sameYear->first() : null;
    }
}
