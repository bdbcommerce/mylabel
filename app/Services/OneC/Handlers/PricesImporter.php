<?php

namespace App\Services\OneC\Handlers;

use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Services\OneC\OneCException;

/**
 * Prices (VAT included) per product × price type from 1C, into product_prices. Product and price type are found
 * by their 1C ids; run the products and price types syncs first. products.base_price is left to the product sync.
 */
class PricesImporter extends InboundImporter
{
    protected function fieldNames(): array
    {
        return ['product_external_id', 'price_type_external_id', 'price'];
    }

    protected function import(array $record): string
    {
        $productId = Product::withTrashed()->where('external_1c_id', $this->required($record, 'product_external_id'))->value('id')
            ?? throw new OneCException(__('crm.sync.errors.unknown_product'));
        $priceTypeId = PriceType::where('external_1c_id', $this->required($record, 'price_type_external_id'))->value('id')
            ?? throw new OneCException(__('crm.sync.errors.unknown_price_type'));

        if (! is_numeric($record['price'] ?? null)) {
            throw new OneCException(__('crm.sync.errors.missing_field', ['field' => 'price']));
        }

        $price = ProductPrice::firstOrNew(['product_id' => $productId, 'price_type_id' => $priceTypeId]);
        $price->price = (float) $record['price'];

        if ($price->exists && ! $price->isDirty()) {
            return 'skipped';
        }

        $price->synced_at = now();

        return self::persist($price);
    }

    protected function recordKey(array $record): string
    {
        return ($record['product_external_id'] ?? '?').'/'.($record['price_type_external_id'] ?? '?');
    }
}
