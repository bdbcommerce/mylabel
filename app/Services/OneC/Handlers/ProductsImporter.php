<?php

namespace App\Services\OneC\Handlers;

use App\Enums\ProductStatus;
use App\Models\Company;
use App\Models\Product;
use App\Services\OneC\SyncResult;
use App\Services\Shop\Slug;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Products from 1C (S16: GET crm/item, every item in one reply). Writes only Product::ONE_C_OWNED_COLUMNS plus the
 * bookkeeping columns, never a CRM-owned one on update (fields 1C doesn't send, such as prices, VAT and dimensions,
 * are left as they are). Looks up by external_1c_id, then sku, soft-deleted rows included, and restores a deleted
 * product 1C still sends. A new SKU gets a unique slug and starts as a draft with no category.
 *
 *  - Only records with crm = 1 are imported (crm_flag); another value is skipped (counted) and, for a product already
 *    here, archived like a missing one.
 *  - The unit is mapped to the CRM's codes (unit_map); an unknown unit is stored as sent and warned about once per run.
 *  - The main supplier: the raw 1C company id is always stored; the company it names is linked when it exists (one
 *    lookup per run), else later by resolveMainSuppliers() (companies import, company-create reply).
 *  - Missing items: a product from 1C that a complete reply no longer lists (or lists with crm ≠ 1) is archived by the
 *    sync (missing_since, status_before_missing) and gets its previous status back when 1C sends it again. A product
 *    staff archived, or one created by hand (no external_1c_id), is never touched. Safety stop: an empty reply, a
 *    count that doesn't match the records, or more than missing_stop_pct % of the 1C products at once archives nothing
 *    (a warning on the run; creating and updating go on).
 *  - A failed record never stops the others (its own savepoint); it is not archived either, since it is in the reply.
 */
class ProductsImporter extends InboundImporter
{
    /**
     * external_1c_id of every record in this reply whose crm flag lets it in (null = flag not configured).
     *
     * @var array<string, true>
     */
    private array $kept = [];

    /**
     * 1C company id => CRM company id, for this run's main suppliers.
     *
     * @var array<string, int>
     */
    private array $suppliers = [];

    /**
     * Unknown 1C unit => number of records.
     *
     * @var array<string, int>
     */
    private array $unknownUnits = [];

    /**
     * @var array<string, mixed>
     */
    private array $endpoint = [];

    /**
     * @var list<mixed>
     */
    private array $raw = [];

    protected function fieldNames(): array
    {
        return [...Product::ONE_C_OWNED_COLUMNS, 'deleted', 'crm'];
    }

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $this->endpoint = $endpoint;
        $this->kept = [];
        $this->unknownUnits = [];
        $result = parent::run($endpoint, $cursor, $subjectId);

        foreach ($this->unknownUnits as $unit => $count) {
            $result->warn(__('crm.sync.products.unknown_unit', ['unit' => $unit, 'count' => $count]));
        }

        $this->archiveMissing($result);

        return $result;
    }

    protected function fetchAll(array $endpoint, ?string $cursor): array
    {
        $this->raw = parent::fetchAll($endpoint, $cursor);
        $field = $endpoint['fields']['main_supplier_external_id'] ?? 'main_supplier_external_id';
        $ids = collect($this->raw)->map(fn (mixed $raw): mixed => is_array($raw) ? data_get($raw, $field) : null)
            ->filter(fn (mixed $id): bool => filled($id))->map(fn (mixed $id): string => trim((string) $id))->unique()->values();
        $this->suppliers = $ids->isEmpty() ? [] : Company::query()->whereIn('external_1c_id', $ids->all())->pluck('id', 'external_1c_id')->all();

        return $this->raw;
    }

    protected function import(array $record): string
    {
        $externalId = filled($record['external_1c_id'] ?? null) ? trim((string) $record['external_1c_id']) : null;

        // QA: with the flag on, a record without the crm field is not for the CRM either.
        if (($this->endpoint['crm_flag'] ?? false) && (string) ($record['crm'] ?? '') !== '1') {
            // Not for the CRM: never created; an existing one is archived after the run (missing from the kept list).
            return 'skipped_flag';
        }

        // In the reply: never archived this run, even when the record itself fails below.
        if ($externalId !== null) {
            $this->kept[$externalId] = true;
        }

        $record['sku'] = trim($this->required($record, 'sku'));
        $product = ($externalId !== null ? Product::withTrashed()->where('external_1c_id', $externalId)->first() : null)
            ?? Product::withTrashed()->where('sku', $record['sku'])->first();

        $isDeletedIn1C = self::truthy($record['deleted'] ?? false);

        if ($product === null && $isDeletedIn1C) {
            return 'skipped';
        }

        $record = $this->normalize($record);
        $isNew = $product === null;
        $product ??= new Product;
        $product->fill(Arr::only($record, Product::ONE_C_OWNED_COLUMNS));

        if ($isNew) {
            $product->name ??= $record['sku'];
            $product->slug = self::uniqueSlug((string) $product->name, $record['sku']);
        }

        // Back in the reply after the sync archived it: its status before that comes back (S16).
        // QA: only a product the sync still holds archived gets its status back; one staff changed meanwhile keeps theirs.
        $wasMissing = $product->exists && $product->missing_since !== null;
        $restoreStatus = $wasMissing && $product->status === ProductStatus::Archived;

        if ($wasMissing) {
            $product->forceFill(array_filter([
                'status' => $restoreStatus ? (ProductStatus::tryFrom((string) $product->status_before_missing) ?? ProductStatus::Draft) : null,
                'missing_since' => null,
                'status_before_missing' => null,
            ], fn (mixed $value, string $key): bool => $key !== 'status' || $value !== null, ARRAY_FILTER_USE_BOTH));
        }

        $changed = $isNew || $product->isDirty();
        $restore = ! $isDeletedIn1C && $product->trashed();

        if ($changed) {
            $product->fill(['source_system' => '1c', 'synced_at' => now()]);
            $product->save();
        }

        if ($restore) {
            $product->restore();
        }

        if ($isDeletedIn1C && ! $product->trashed()) {
            $product->delete();

            return 'updated';
        }

        return match (true) {
            $isNew => 'created',
            $restoreStatus => 'restored',
            $changed || $restore => 'updated',
            default => 'skipped',
        };
    }

    /**
     * Text columns as text (code arrives as a number, mxik must keep its leading zeros), blanks as null, the unit
     * mapped to the CRM's codes and the main supplier resolved.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function normalize(array $record): array
    {
        foreach (['external_1c_id', 'name', 'barcode', 'class_code', 'package_code', 'acc_code', 'acc_name', 'short_name', 'main_supplier_external_id', 'supplier_ref'] as $field) {
            if (array_key_exists($field, $record)) {
                $value = is_scalar($record[$field]) ? trim((string) $record[$field]) : null;
                $record[$field] = $value === '' ? null : $value;
            }
        }

        if (array_key_exists('unit', $record)) {
            $record['unit'] = $this->unit($record['unit']);
        }

        if (array_key_exists('main_supplier_external_id', $record)) {
            $record['main_supplier_id'] = $record['main_supplier_external_id'] !== null ? ($this->suppliers[$record['main_supplier_external_id']] ?? null) : null;
        }

        return $record;
    }

    private function unit(mixed $value): string
    {
        $sent = is_scalar($value) ? trim((string) $value) : '';

        if ($sent === '') {
            return 'pcs';
        }

        $key = rtrim(mb_strtolower($sent), '.');
        $map = (array) ($this->endpoint['unit_map'] ?? []);

        if (isset($map[$key])) {
            return (string) $map[$key];
        }

        if (in_array($key, array_values($map), true)) {
            return $key;
        }

        $this->unknownUnits[$sent] = ($this->unknownUnits[$sent] ?? 0) + 1;

        return mb_substr($sent, 0, 16);
    }

    /**
     * Archive the 1C products this complete reply no longer lists (or lists with crm ≠ 1), unless the safety stop
     * applies.
     */
    private function archiveMissing(SyncResult $result): void
    {
        $records = count($this->raw);

        if ($records === 0 || ($this->reportedCount !== null && $this->reportedCount !== $records)) {
            $result->warn(__('crm.sync.products.incomplete', ['count' => $this->reportedCount ?? 0, 'records' => $records]));

            return;
        }

        $candidates = Product::query()->whereNotNull('external_1c_id')->whereNull('missing_since')
            ->where('status', '!=', ProductStatus::Archived->value)
            ->whereNotIn('external_1c_id', array_keys($this->kept))->get(['id', 'external_1c_id', 'status']);

        if ($candidates->isEmpty()) {
            return;
        }

        $total = Product::query()->whereNotNull('external_1c_id')->count();
        $limit = (float) ($this->endpoint['missing_stop_pct'] ?? 10);

        if ($total > 0 && $candidates->count() * 100 / $total > $limit) {
            $result->warn(__('crm.sync.products.safety_stop', ['count' => $candidates->count(), 'total' => $total, 'pct' => $limit]));

            return;
        }

        DB::transaction(function () use ($candidates, $result): void {
            foreach ($candidates as $product) {
                $product->forceFill([
                    'status_before_missing' => $product->status instanceof ProductStatus ? $product->status->value : (string) $product->status,
                    'missing_since' => now(),
                    'status' => ProductStatus::Archived,
                ])->save();
                $result->add('archived');
            }
        });
    }

    /**
     * Link products waiting for their main supplier to the companies that now carry that 1C id: one statement for all
     * of them (companies import, company-create reply).
     */
    public static function resolveMainSuppliers(): int
    {
        return Product::withTrashed()->whereNull('main_supplier_id')->whereNotNull('main_supplier_external_id')
            ->whereIn('main_supplier_external_id', Company::withTrashed()->whereNotNull('external_1c_id')->select('external_1c_id'))
            ->update(['main_supplier_id' => DB::raw('(select companies.id from companies where companies.external_1c_id = products.main_supplier_external_id limit 1)')]);
    }

    public static function uniqueSlug(string $name, string $sku): string
    {
        $base = Slug::from($name) ?: Slug::from($sku) ?: 'product';
        $slug = $base;

        for ($suffix = 2; Product::withTrashed()->where('slug', $slug)->exists(); $suffix++) {
            $slug = $suffix === 2 ? $base.'-'.Slug::from($sku) : "{$base}-{$suffix}";
        }

        return $slug;
    }
}
