<?php

namespace App\Services\OneC\Handlers;

use App\Models\PriceType;

/**
 * Price types (Mijoz / Dasturiy integrator / Diler) from 1C, matched by external_1c_id, then by code.
 * is_default stays CRM-owned.
 */
class PriceTypesImporter extends InboundImporter
{
    protected function fieldNames(): array
    {
        return ['external_1c_id', 'code', 'name'];
    }

    protected function import(array $record): string
    {
        $externalId = $this->required($record, 'external_1c_id');
        $code = (string) ($record['code'] ?? $externalId);

        $priceType = PriceType::where('external_1c_id', $externalId)->first()
            ?? PriceType::where('code', $code)->first()
            ?? new PriceType;

        $priceType->fill([
            'external_1c_id' => $externalId,
            'code' => $code,
            'name' => $record['name'] ?? ($priceType->name ?? $code),
        ]);

        return self::persist($priceType);
    }
}
