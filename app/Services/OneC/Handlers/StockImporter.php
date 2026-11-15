<?php

namespace App\Services\OneC\Handlers;

use App\Models\Product;
use App\Models\StockBalance;
use App\Models\Warehouse;
use App\Services\OneC\OneCException;

/**
 * On-hand stock per product × warehouse from 1C: the only writer of stock_balances (user, 2026-10-15).
 * Reservations are CRM-owned and untouched.
 */
class StockImporter extends InboundImporter
{
    protected function fieldNames(): array
    {
        return ['product_external_id', 'warehouse_external_id', 'quantity'];
    }

    protected function import(array $record): string
    {
        $productId = Product::withTrashed()->where('external_1c_id', $this->required($record, 'product_external_id'))->value('id')
            ?? throw new OneCException(__('crm.sync.errors.unknown_product'));
        $warehouseId = Warehouse::where('external_1c_id', $this->required($record, 'warehouse_external_id'))->value('id')
            ?? throw new OneCException(__('crm.sync.errors.unknown_warehouse'));

        if (! is_numeric($record['quantity'] ?? null)) {
            throw new OneCException(__('crm.sync.errors.missing_field', ['field' => 'quantity']));
        }

        $balance = StockBalance::firstOrNew(['product_id' => $productId, 'warehouse_id' => $warehouseId]);
        $balance->on_hand = (float) $record['quantity'];

        if ($balance->exists && ! $balance->isDirty()) {
            return 'skipped';
        }

        $balance->synced_at = now();

        return self::persist($balance);
    }

    protected function recordKey(array $record): string
    {
        return ($record['product_external_id'] ?? '?').'/'.($record['warehouse_external_id'] ?? '?');
    }
}
