<?php

namespace App\Services\OneC\Handlers;

use App\Models\Product;
use App\Services\Shop\Slug;
use Illuminate\Support\Arr;

/**
 * Products from 1C. Writes only Product::ONE_C_OWNED_COLUMNS plus the bookkeeping columns, never a CRM-owned one
 * on update. Looks up by external_1c_id, then sku, soft-deleted rows included, and restores a deleted product 1C
 * still sends. A new SKU gets a unique slug and starts as a draft (status is CRM-owned). A truthy `deleted` from
 * 1C soft-deletes the product.
 */
class ProductsImporter extends InboundImporter
{
    protected function fieldNames(): array
    {
        return [...Product::ONE_C_OWNED_COLUMNS, 'deleted'];
    }

    protected function import(array $record): string
    {
        $externalId = $record['external_1c_id'] ?? null;
        $sku = $this->required($record, 'sku');

        $product = (filled($externalId) ? Product::withTrashed()->where('external_1c_id', $externalId)->first() : null)
            ?? Product::withTrashed()->where('sku', $sku)->first();

        $isDeletedIn1C = self::truthy($record['deleted'] ?? false);

        if ($product === null && $isDeletedIn1C) {
            return 'skipped';
        }

        $isNew = $product === null;
        $product ??= new Product;
        $product->fill(Arr::only($record, Product::ONE_C_OWNED_COLUMNS));

        if ($isNew) {
            $product->name ??= $sku;
            $product->slug = self::uniqueSlug((string) $product->name, $sku);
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
            $changed || $restore => 'updated',
            default => 'skipped',
        };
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
