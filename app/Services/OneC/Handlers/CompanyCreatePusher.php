<?php

namespace App\Services\OneC\Handlers;

use App\Enums\DocumentHistoryEvent;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Services\Companies\CompanyHistory;
use App\Services\OneC\GoodsReceiptExpenseSync;
use App\Services\OneC\OfferSync;
use App\Services\OneC\OneCException;
use App\Services\OneC\PurchaseOrderSync;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Creates a company in 1C from its STIR (CRM → 1C) and stores the 1C id 1C returns. Run for one company (the
 * subject) or, from "Sync now", for every company with a STIR and no 1C id yet. What 1C does with a STIR it
 * already has is TODO in the template; returning that company's id works the same here.
 */
class CompanyCreatePusher extends OutboundPusher
{
    protected function pending(?string $subjectId): Collection
    {
        $query = Company::query();

        if ($subjectId !== null) {
            return $query->whereKey($subjectId)->get();
        }

        // A Mini App registration waiting for review (or rejected) is not a company yet: never sent to 1C.
        return $query->whereNotNull('tax_id')->whereNull('external_1c_id')->where('registration_status', RegistrationStatus::Approved)->orderBy('id')->limit(self::BATCH)->get();
    }

    /**
     * @param  Company  $record
     */
    protected function push(Model $record, array $endpoint): string
    {
        if (blank($record->tax_id)) {
            throw new OneCException(__('crm.sync.errors.no_stir'), 422);
        }

        if (filled($record->external_1c_id)) {
            return 'skipped';
        }

        $payload = [
            'tax_id' => $record->tax_id,
            'legal_name' => $record->legal_name,
            'short_name' => $record->short_name,
            'vat_code' => $record->vat_code,
            'is_client' => $record->is_client,
            'is_supplier' => $record->is_supplier,
            'phone' => $record->phone,
            'email' => $record->email,
        ];

        $response = $this->send($endpoint, self::mapOut($payload, (array) ($endpoint['fields'] ?? [])), "company:{$record->id}:create");
        $externalId = data_get($response, $endpoint['response_id_path'] ?? 'id');

        if (blank($externalId) || ! is_scalar($externalId)) {
            throw new OneCException(__('crm.sync.errors.no_id_returned'), 422);
        }

        if (Company::withTrashed()->where('external_1c_id', (string) $externalId)->whereKeyNot($record->id)->exists()) {
            throw new OneCException(__('crm.sync.errors.id_taken', ['id' => $externalId]), 409);
        }

        $record->forceFill(['external_1c_id' => (string) $externalId])->save();
        app(CompanyHistory::class)->event($record, DocumentHistoryEvent::LinkedToOneC, null, meta: ['external_1c_id' => (string) $externalId], source: StatusChangeSource::OneC);
        // Website offers waiting for this company in 1C (S4 QA D1) go now.
        app(OfferSync::class)->companyReady($record->id);
        // Purchase orders waiting for this supplier in 1C (S12 G27) go now.
        app(PurchaseOrderSync::class)->companyReady($record->id);
        // ... and receipt expenses waiting for this provider (S12 addendum §5).
        app(GoodsReceiptExpenseSync::class)->companyReady($record->id);
        // Products naming this company as their 1C main supplier (S16) get linked.
        ProductsImporter::resolveMainSuppliers();

        return 'created';
    }

    protected function recordKey(Model $record): string
    {
        return (string) ($record->getAttribute('tax_id') ?? $record->getKey());
    }
}
