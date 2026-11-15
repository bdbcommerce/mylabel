<?php

namespace App\Services\OneC\Handlers;

use App\Models\Warehouse;

/**
 * Warehouses (stock names) from 1C, matched by external_1c_id, then by code. address/is_active stay CRM-owned.
 */
class WarehousesImporter extends InboundImporter
{
    protected function fieldNames(): array
    {
        return ['external_1c_id', 'code', 'name'];
    }

    protected function import(array $record): string
    {
        $externalId = $this->required($record, 'external_1c_id');
        $code = (string) ($record['code'] ?? $externalId);

        $warehouse = Warehouse::where('external_1c_id', $externalId)->first()
            ?? Warehouse::where('code', $code)->first()
            ?? new Warehouse;

        $warehouse->fill([
            'external_1c_id' => $externalId,
            'code' => $code,
            'name' => $record['name'] ?? ($warehouse->name ?? $code),
        ]);

        return self::persist($warehouse);
    }
}
