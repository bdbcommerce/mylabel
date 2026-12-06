<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\DeliverySync;
use App\Services\OneC\OneCException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Send one completed delivery to 1C as a shipment (DeliverySync::push). A failure is recorded with its back-off on
 * the delivery; the every-minute "Shipments → 1C" run retries it when due, so this job itself never retries.
 */
class PushDeliveryToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public string $deliveryId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->deliveryId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-delivery:{$this->deliveryId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(DeliverySync $deliverySync): void
    {
        try {
            $deliverySync->push($this->deliveryId);
        } catch (OneCException) {
            // Recorded on the delivery and in integration_logs; retried by the scheduled Shipments → 1C run.
        }
    }
}
