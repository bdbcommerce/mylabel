<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncState;
use App\Models\PriceType;
use App\Models\SalesContract;
use App\Models\Warehouse;
use App\Services\OneC\OneCException;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Pushes a document type with lines to 1C. A document in a pushable status with no 1C id yet is created there;
 * one already in 1C is pushed again (status endpoint) when it changed since its last push or its last push failed.
 * The result is stored quietly (external_1c_id/number, sync_state, synced_at) so updated_at does not move.
 */
abstract class DocumentPusher extends OutboundPusher
{
    /**
     * @return class-string<Model>
     */
    abstract protected function modelClass(): string;

    /**
     * Statuses (values) in which a document is sent to 1C for the first time.
     *
     * @return list<string>
     */
    abstract protected function pushableStatuses(): array;

    /**
     * Prefix of the per-document idempotency key, e.g. "order".
     */
    abstract protected function keyPrefix(): string;

    /**
     * Statuses (values) whose change is pushed for a document 1C already has; null = every status.
     *
     * @return list<string>|null
     */
    protected function updatableStatuses(): ?array
    {
        return null;
    }

    /**
     * Columns of this document type that never leave the CRM (on top of the internal ones).
     *
     * @return list<string>
     */
    protected function payloadExcept(): array
    {
        return [];
    }

    protected function pending(?string $subjectId): Collection
    {
        /** @var Builder<Model> $query */
        $query = $this->modelClass()::query()->with(['company', 'items.product']);

        if ($subjectId !== null) {
            return $query->whereKey($subjectId)->get();
        }

        return $query
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $new) => $new->whereNull('external_1c_id')->whereIn('status', $this->pushableStatuses()))
                    ->orWhere(fn (Builder $known) => $known->whereNotNull('external_1c_id')
                        ->when($this->updatableStatuses(), fn (Builder $statuses, array $values) => $statuses->whereIn('status', $values))
                        ->where(fn (Builder $dirty) => $dirty
                            ->whereNull('synced_at')
                            ->orWhereColumn('updated_at', '>', 'synced_at')
                            ->orWhere('sync_state', SyncState::Failed->value)));
            })
            ->orderBy('updated_at')
            ->limit(self::BATCH)
            ->get();
    }

    protected function push(Model $record, array $endpoint): string
    {
        $status = $record->getAttribute('status');
        $statusValue = $status instanceof BackedEnum ? $status->value : (string) $status;
        $key = "{$this->keyPrefix()}:{$record->getKey()}:{$statusValue}";

        if (blank($record->getAttribute('external_1c_id'))) {
            $response = $this->send($endpoint, self::documentPayload($record, $endpoint, $this->payloadExcept()), $key);
            $externalId = data_get($response, $endpoint['response_id_path'] ?? 'id');

            if (blank($externalId) || ! is_scalar($externalId)) {
                throw new OneCException(__('crm.sync.errors.no_id_returned'), 422);
            }

            $this->markSynced($record, [
                'external_1c_id' => (string) $externalId,
                'external_1c_number' => data_get($response, $endpoint['response_number_path'] ?? 'number'),
            ]);

            return 'created';
        }

        $statusEndpoint = (array) ($endpoint['status'] ?? []);

        if (blank($statusEndpoint['method'] ?? null) || blank($statusEndpoint['path'] ?? null)) {
            return 'skipped';
        }

        $payload = ['external_1c_id' => $record->getAttribute('external_1c_id'), 'number' => $record->getAttribute('number'), 'status' => $statusValue];
        $this->send($statusEndpoint + ['query' => []], self::mapOut($payload, (array) ($statusEndpoint['fields'] ?? [])), $key, $record->getAttribute('external_1c_id'));
        $this->markSynced($record, []);

        return 'updated';
    }

    /**
     * The document as our canonical payload (internal user ids and sync columns left out, company and product
     * referenced by their 1C ids), renamed through the endpoint's fields / line_fields.
     *
     * @param  array<string, mixed>  $endpoint
     * @param  list<string>  $alsoExcept
     * @return array<string, mixed>
     */
    public static function documentPayload(Model $record, array $endpoint, array $alsoExcept = []): array
    {
        $internal = ['manager_id', 'created_by', 'approved_by', 'submitted_by', 'received_by', 'assigned_user_id', 'contact_user_id',
            'delivery_address_id', 'ocr_payload', 'ocr_confidence', 'sync_state', 'synced_at', 'external_1c_id', 'external_1c_number',
            'created_at', 'updated_at', 'deleted_at', ...$alsoExcept];

        $payload = self::plainAttributes($record, $internal);
        $payload['date'] = self::plainAttributes($record)['created_at'] ?? null;
        $payload['company_external_id'] = $record->getRelationValue('company')?->external_1c_id;
        $payload['company_tax_id'] = $record->getRelationValue('company')?->tax_id;

        if ($record->getAttribute('warehouse_id') !== null) {
            $payload['warehouse_external_id'] = Warehouse::whereKey($record->getAttribute('warehouse_id'))->value('external_1c_id');
        }

        if ($record->getAttribute('price_type_id') !== null) {
            $payload['price_type_external_id'] = PriceType::whereKey($record->getAttribute('price_type_id'))->value('external_1c_id');
        }

        if ($record->getAttribute('sales_contract_id') !== null) {
            $contract = SalesContract::find($record->getAttribute('sales_contract_id'));
            $payload['sales_contract_number'] = $contract?->number;
            $payload['sales_contract_date'] = $contract?->contract_date?->format('Y-m-d');
            $payload['sales_contract_external_id'] = $contract?->external_1c_id;
        }

        $lineFields = (array) ($endpoint['line_fields'] ?? []);
        $lines = $record->getRelationValue('items')->map(function (Model $item) use ($lineFields): array {
            // list_unit_price is a CRM-only KPI snapshot (S15a-2, addendum §7): never sent to 1C.
            $line = self::plainAttributes($item, ['id', 'created_at', 'updated_at', 'list_unit_price']);
            $line['product_external_id'] = $item->getRelationValue('product')?->external_1c_id;

            return self::mapOut($line, $lineFields);
        })->values()->all();

        $mapped = self::mapOut($payload, (array) ($endpoint['fields'] ?? []));
        $mapped[$endpoint['lines_key'] ?? 'lines'] = $lines;

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function markSynced(Model $record, array $values): void
    {
        Model::withoutTimestamps(fn () => $record->forceFill($values + ['sync_state' => SyncState::Synced, 'synced_at' => now()])->saveQuietly());
    }

    protected function markFailed(Model $record): void
    {
        Model::withoutTimestamps(fn () => $record->forceFill(['sync_state' => SyncState::Failed])->saveQuietly());
    }
}
