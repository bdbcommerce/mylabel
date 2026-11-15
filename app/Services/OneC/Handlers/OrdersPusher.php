<?php

namespace App\Services\OneC\Handlers;

use App\Models\Order;
use App\Services\OneC\DeliverySync;
use App\Services\OneC\InvoiceSync;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Orders to 1C: created once accepted (stock is reserved from then on), then status changes. The "delivered" status
 * is a status only: the realisation comes from the shipments (§7d, DeliverySync), except for service-only orders
 * (S10 F11). A quantity reduction on an accepted order (S10 F3) is sent as the whole order through the optional
 * 'update' endpoint, else through 'status' like any change. A cancellation is never sent (user, 2026-10-21): staff
 * cancel the order in 1C by hand, and the order page reminds them. Once 1C has the order, its waiting shipments go.
 */
class OrdersPusher extends DocumentPusher
{
    protected function modelClass(): string
    {
        return Order::class;
    }

    protected function pushableStatuses(): array
    {
        return ['accepted', 'delivered'];
    }

    protected function updatableStatuses(): ?array
    {
        return ['accepted', 'delivered'];
    }

    /**
     * The internal note is never sent to 1C (order header, user 2026-10-21); the contract goes as its number/1C id.
     */
    protected function payloadExcept(): array
    {
        return ['notes', 'sales_contract_id'];
    }

    protected function keyPrefix(): string
    {
        return 'order';
    }

    protected function push(Model $record, array $endpoint): string
    {
        $update = (array) ($endpoint['update'] ?? []);

        if (filled($record->getAttribute('external_1c_id')) && filled($update['method'] ?? null) && filled($update['path'] ?? null)) {
            $status = $record->getAttribute('status');
            $statusValue = $status instanceof BackedEnum ? $status->value : (string) $status;
            $key = "order:{$record->getKey()}:{$statusValue}:".$record->getAttribute('updated_at')?->getTimestamp();
            $payload = self::documentPayload($record, $endpoint, $this->payloadExcept()) + ['external_1c_id' => $record->getAttribute('external_1c_id')];

            $this->send($update + ['query' => []], $payload, $key, $record->getAttribute('external_1c_id'));
            $this->markSynced($record, []);

            return 'updated';
        }

        $outcome = parent::push($record, $endpoint);

        if ($outcome === 'created') {
            app(DeliverySync::class)->orderReady((string) $record->getKey());
            app(InvoiceSync::class)->orderReady((string) $record->getKey());
        }

        return $outcome;
    }
}
