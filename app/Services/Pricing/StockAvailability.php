<?php

namespace App\Services\Pricing;

use App\Enums\DeliveryStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\ReservationStatus;
use App\Enums\ServiceItemKind;
use App\Enums\ServiceTicketStatus;
use App\Models\DeliveryItem;
use App\Models\ServiceTicketItem;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\SyncCursor;
use App\Models\Warehouse;

/**
 * Available stock = on hand (written only by the 1C sync) minus active CRM reservations, in the default warehouse
 * (setting stock.default_warehouse_id, else the only active one), minus goods already handed over on completed
 * deliveries that 1C's on-hand can't reflect yet (S10 F8.1): the shipment isn't confirmed by 1C, or was confirmed
 * after the last successful stock sync started. Their reservation is consumed at completion, while 1C's on-hand
 * drops only after it posts the shipment and the next stock sync runs.
 */
class StockAvailability
{
    public function defaultWarehouseId(): ?int
    {
        $configured = Setting::lookup('stock.default_warehouse_id');

        if ($configured !== null) {
            return (int) $configured;
        }

        $active = Warehouse::where('is_active', true)->limit(2)->pluck('id');

        return $active->count() === 1 ? (int) $active->first() : null;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, float> available qty per product id (missing balance = 0 on hand)
     */
    public function forProducts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $warehouseId = $this->defaultWarehouseId();

        $onHand = StockBalance::query()
            ->whereIn('product_id', $productIds)
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(on_hand) as qty')
            ->pluck('qty', 'product_id');

        $reserved = StockReservation::query()
            ->whereIn('product_id', $productIds)
            ->where('status', ReservationStatus::Active)
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(qty) as qty')
            ->pluck('qty', 'product_id');

        $shipped = $this->shippedNotInOneCStock($productIds, $warehouseId);
        $usedInService = $this->usedInServiceNotInOneCStock($productIds);

        $available = [];
        foreach ($productIds as $productId) {
            $available[$productId] = (float) ($onHand[$productId] ?? 0) - (float) ($reserved[$productId] ?? 0) - (float) ($shipped[$productId] ?? 0)
                - (float) ($usedInService[$productId] ?? 0);
        }

        return $available;
    }

    /**
     * S14 (review §3.1, §8 default 5): goods used on closed service tickets whose "service parts used" document 1C's
     * on-hand can't reflect yet (not synced, or synced after the last stock sync started). Their reservations were
     * consumed at close; without this the parts could be sold twice.
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    public function usedInServiceNotInOneCStock(array $productIds): array
    {
        $lastStockSync = SyncCursor::query()
            ->where('system', IntegrationSystem::OneC)
            ->where('entity', OneCSyncType::Stock->value)
            ->value('last_synced_at');

        return ServiceTicketItem::query()
            ->join('service_tickets', 'service_tickets.id', '=', 'service_ticket_items.service_ticket_id')
            ->whereIn('service_ticket_items.product_id', $productIds)
            ->where('service_ticket_items.kind', ServiceItemKind::Part->value)
            ->where('service_tickets.status', ServiceTicketStatus::Closed->value)
            ->whereNull('service_tickets.deleted_at')
            ->where('service_ticket_items.qty', '>', 0)
            ->where(fn ($query) => $query->whereNull('service_tickets.synced_at')
                ->when($lastStockSync !== null, fn ($query) => $query->orWhere('service_tickets.synced_at', '>', $lastStockSync)))
            ->groupBy('service_ticket_items.product_id')
            ->selectRaw('service_ticket_items.product_id as product_id, SUM(service_ticket_items.qty) as qty')
            ->pluck('qty', 'product_id')
            ->map(fn (mixed $qty): float => (float) $qty)
            ->all();
    }

    /**
     * Accepted qty per product on completed deliveries whose shipment 1C's stock can't reflect yet.
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    public function shippedNotInOneCStock(array $productIds, ?int $warehouseId): array
    {
        $lastStockSync = SyncCursor::query()
            ->where('system', IntegrationSystem::OneC)
            ->where('entity', OneCSyncType::Stock->value)
            ->value('last_synced_at');

        return DeliveryItem::query()
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->join('order_items', 'order_items.id', '=', 'delivery_items.order_item_id')
            ->whereIn('order_items.product_id', $productIds)
            ->whereIn('deliveries.status', [DeliveryStatus::Delivered->value, DeliveryStatus::Partial->value])
            ->whereNull('deliveries.deleted_at')
            ->where('delivery_items.qty_accepted', '>', 0)
            ->when($warehouseId !== null, fn ($query) => $query->where('deliveries.warehouse_id', $warehouseId))
            ->where(fn ($query) => $query->whereNull('deliveries.synced_at')
                ->when($lastStockSync !== null, fn ($query) => $query->orWhere('deliveries.synced_at', '>', $lastStockSync)))
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id as product_id, SUM(delivery_items.qty_accepted) as qty')
            ->pluck('qty', 'product_id')
            ->map(fn (mixed $qty): float => (float) $qty)
            ->all();
    }
}
