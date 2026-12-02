<?php

namespace App\Services\Documents;

use App\Enums\DeliveryStatus;
use App\Enums\KpiTrigger;
use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Enums\SyncState;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockReservation;
use App\Services\Kpi\KpiDirty;

/**
 * The automatic accepted → delivered step of an order (S10 F2), run at the end of the transaction that completes a
 * delivery or reduces an order line, with the order and its lines already locked by the caller. It applies when
 * every goods line's accepted qty reached its ordered qty, no delivery is pending and something was accepted at
 * all (an order whose lines were all reduced to 0 without any delivery is cancelled instead). Leftover active
 * reservations (normally none) are released; the order's 1C status push is queued as for any status change.
 */
class OrderFulfilment
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * @param  string|null  $comment  the history comment (the delivery number when a delivery triggered it)
     */
    public function deliverIfFulfilled(Order $locked, ?string $comment = null): bool
    {
        if ($locked->status !== OrderStatus::Accepted) {
            return false;
        }

        $goods = array_filter($locked->lineQuantities(), fn (array $line): bool => $line['goods']);

        if ($goods === [] || $locked->deliveries()->where('status', DeliveryStatus::Pending)->exists()) {
            return false;
        }

        $acceptedTotal = 0;

        foreach ($goods as $line) {
            if (Quantity::milli($line['accepted']) < Quantity::milli($line['ordered'])) {
                return false;
            }

            $acceptedTotal += Quantity::milli($line['accepted']);
        }

        if ($acceptedTotal <= 0) {
            return false;
        }

        $released = StockReservation::query()
            ->where('reservable_type', (new OrderItem)->getMorphClass())
            ->whereIn('reservable_id', $locked->items->map(fn (OrderItem $item): string => (string) $item->id)->all())
            ->where('status', ReservationStatus::Active)
            ->update(['status' => ReservationStatus::Released, 'updated_at' => now()]);

        self::markDelivered($locked);
        $this->history->record($locked, OrderStatus::Accepted, OrderStatus::Delivered, null, $comment, null, array_filter([
            'auto' => true,
            'released' => $released ?: null,
        ]));
        // S15a (review §2.2 #9): Reduce / Close remaining may turn an order whose invoices are all paid delivered.
        app(KpiDirty::class)->order($locked, null, KpiTrigger::OrderDelivered);

        return true;
    }

    /**
     * accepted → delivered, with the status queued for 1C (a push that already failed stays flagged).
     */
    public static function markDelivered(Order $locked): void
    {
        $locked->fill([
            'status' => OrderStatus::Delivered,
            'sync_state' => $locked->sync_state === SyncState::Failed ? SyncState::Failed : SyncState::Pending,
        ])->save();
    }
}
