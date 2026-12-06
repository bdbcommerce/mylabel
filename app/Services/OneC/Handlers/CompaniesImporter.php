<?php

namespace App\Services\OneC\Handlers;

use App\Enums\DocumentHistoryEvent;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\PriceType;
use App\Services\Companies\CompanyHistory;
use App\Services\OneC\GoodsReceiptExpenseSync;
use App\Services\OneC\PurchaseOrderSync;
use App\Services\OneC\SyncResult;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * Companies (clients and suppliers) from 1C, matched by external_1c_id, then by STIR (tax_id) among companies not
 * linked yet (archived ones included; when several share the STIR the first is linked and a warning logged, S8 E8).
 * Only the fields 1C actually sends are written; manager, notes, credit terms and the default contact stay
 * CRM-owned. S8 rules (user, 2026-11-04):
 * - is_client / is_supplier: 1C may only switch a flag on, never off (decision 1); a switch-on is logged;
 * - price type is CRM-owned: 1C fills it only when the company has none (decision 1);
 * - a company archived in the CRM is never restored by 1C (decision 9): its fields are updated, it stays archived
 *   and the history says so.
 */
class CompaniesImporter extends InboundImporter
{
    /**
     * Company columns the 1C company sync may write.
     *
     * @var list<string>
     */
    public const ONE_C_OWNED_COLUMNS = ['external_1c_id', 'legal_name', 'short_name', 'tax_id', 'vat_code', 'is_client', 'is_supplier', 'phone', 'email'];

    protected function fieldNames(): array
    {
        return [...self::ONE_C_OWNED_COLUMNS, 'price_type_external_id'];
    }

    /**
     * S16: after the companies are in, products naming them as their 1C main supplier are linked (one statement).
     */
    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = parent::run($endpoint, $cursor, $subjectId);
        ProductsImporter::resolveMainSuppliers();

        return $result;
    }

    protected function import(array $record): string
    {
        $externalId = $this->required($record, 'external_1c_id');
        $taxId = filled($record['tax_id'] ?? null) ? preg_replace('/\D+/', '', (string) $record['tax_id']) : null;

        $company = Company::withTrashed()->where('external_1c_id', $externalId)->first()
            ?? ($taxId ? $this->unlinkedByStir($taxId, $externalId) : null);

        $isNew = $company === null;
        $linksNow = ! $isNew && blank($company->external_1c_id);
        $company ??= new Company;

        $values = Arr::only($record, self::ONE_C_OWNED_COLUMNS);
        $values['tax_id'] = $taxId ?? ($values['tax_id'] ?? null);
        $switchedOn = [];

        foreach (['is_client', 'is_supplier'] as $flag) {
            if (! array_key_exists($flag, $values)) {
                continue;
            }

            $on = self::truthy($values[$flag]);
            unset($values[$flag]);

            if ($isNew) {
                $values[$flag] = $on;
            } elseif ($on && ! $company->getAttribute($flag)) {
                $values[$flag] = true;
                $switchedOn[] = $flag;
            }
        }

        if (filled($record['price_type_external_id'] ?? null) && $company->price_type_id === null) {
            $values['price_type_id'] = PriceType::where('external_1c_id', $record['price_type_external_id'])->value('id');
        }

        $company->fill(array_filter($values, fn (mixed $value): bool => $value !== null));

        if ($isNew) {
            $this->required($record, 'legal_name');
        }

        $result = self::persist($company);
        $history = app(CompanyHistory::class);

        if ($isNew) {
            $history->created($company, null, source: StatusChangeSource::OneC);
        }

        if ($linksNow) {
            $history->event($company, DocumentHistoryEvent::LinkedToOneC, null, meta: ['external_1c_id' => $externalId], source: StatusChangeSource::OneC);
            // POs and receipt expenses waiting for this company in 1C go now (S12, as after create-by-STIR).
            app(PurchaseOrderSync::class)->companyReady($company->id);
            app(GoodsReceiptExpenseSync::class)->companyReady($company->id);
        }

        foreach ($switchedOn as $flag) {
            $history->fieldChanged($company, $flag, false, true, null, source: StatusChangeSource::OneC);
        }

        if ($company->trashed()) {
            $history->event($company, DocumentHistoryEvent::KeptArchivedFromOneC, null, source: StatusChangeSource::OneC);
            Log::info('1C sent a company archived in the CRM; it stays archived.', ['company_id' => $company->id, 'external_1c_id' => $externalId]);
        }

        return $result;
    }

    /**
     * The first not-yet-linked company with this STIR; a warning when there are several (branches).
     */
    private function unlinkedByStir(string $taxId, string $externalId): ?Company
    {
        $candidates = Company::withTrashed()->where('tax_id', $taxId)->whereNull('external_1c_id')->orderBy('id')->limit(2)->get();

        if ($candidates->count() > 1) {
            Log::warning('1C company matched several CRM companies by STIR; linking the first.', ['tax_id' => $taxId, 'external_1c_id' => $externalId, 'company_ids' => $candidates->pluck('id')->all()]);
        }

        return $candidates->first();
    }
}
