<?php

namespace App\Services\Documents;

use App\Enums\ReservationStatus;
use App\Models\OrderItem;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Pricing\StockAvailability;

/**
 * Quantity splits of an order line's reservations (S10 F7). Acceptance gives a goods line one active row; a
 * completed delivery consumes its accepted qty and a line reduction releases the reduced qty. A row used up
 * completely changes its own status; a row used in part keeps the rest active and a new row records the part, so
 * the per-line history stays exact. Callers hold the order and its lines locked.
 */
class OrderReservations
{
    public function __construct(private StockAvailability $stock) {}

    /**
     * Consume $qty of the line's active reservation; returns the consumed row (null when $qty is 0). When the active
     * rows hold less (orders reserved before S10) the shortfall is recorded as consumed too, so the row always
     * carries the full accepted qty.
     */
    public function consume(OrderItem $item, float $qty, ?User $actor): ?StockReservation
    {
        return $this->split($item, Quantity::milli($qty), ReservationStatus::Consumed, $actor, recordShortfall: true);
    }

    /**
     * Release $qty of the line's active reservation (only what is actually active); returns the released row.
     */
    public function release(OrderItem $item, float $qty, ?User $actor): ?StockReservation
    {
        return $this->split($item, Quantity::milli($qty), ReservationStatus::Released, $actor, recordShortfall: false);
    }

    /**
     * Active qty of the line, in thousandths.
     */
    public function activeMilli(OrderItem $item): int
    {
        return $item->reservations()->where('status', ReservationStatus::Active)->get(['qty'])
            ->sum(fn (StockReservation $row): int => Quantity::milli($row->qty));
    }

    private function split(OrderItem $item, int $wanted, ReservationStatus $to, ?User $actor, bool $recordShortfall): ?StockReservation
    {
        if ($wanted <= 0) {
            return null;
        }

        $active = $item->reservations()->where('status', ReservationStatus::Active)->orderBy('id')->lockForUpdate()->get();
        $left = $wanted;
        $result = null;

        foreach ($active as $row) {
            if ($left <= 0) {
                break;
            }

            $rowQty = Quantity::milli($row->qty);

            if ($rowQty <= $left) {
                $row->update(['status' => $to]);
                $left -= $rowQty;
                $result ??= $row;

                continue;
            }

            $row->update(['qty' => Quantity::fromMilli($rowQty - $left)]);
            $part = $this->newRow($item, $row->warehouse_id, $left, $to, $actor);
            $result ??= $part;
            $left = 0;
        }

        if ($left > 0 && $recordShortfall) {
            $warehouseId = $active->first()?->warehouse_id ?? $this->stock->defaultWarehouseId();

            if ($warehouseId !== null) {
                $extra = $this->newRow($item, $warehouseId, $left, $to, $actor);
                $result ??= $extra;
            }
        }

        return $result;
    }

    private function newRow(OrderItem $item, int $warehouseId, int $milli, ReservationStatus $status, ?User $actor): StockReservation
    {
        return $item->reservations()->create([
            'product_id' => $item->product_id,
            'warehouse_id' => $warehouseId,
            'qty' => Quantity::fromMilli($milli),
            'status' => $status,
            'created_by' => $actor?->id,
        ]);
    }
}
