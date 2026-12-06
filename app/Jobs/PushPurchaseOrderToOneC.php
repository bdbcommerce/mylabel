<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\OneCException;
use App\Services\OneC\PurchaseOrderSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Send one approved purchase order to 1C (PurchaseOrderSync::push). A failure is recorded with its back-off on
 * the PO; the every-minute "Purchase orders → 1C" run retries it when due, so this job itself never retries.
 */
class PushPurchaseOrderToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public string $purchaseOrderId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->purchaseOrderId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-purchase-order:{$this->purchaseOrderId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(PurchaseOrderSync $purchaseOrderSync): void
    {
        try {
            $purchaseOrderSync->push($this->purchaseOrderId);
        } catch (OneCException) {
            // Recorded on the PO and in integration_logs; retried by the scheduled Purchase orders → 1C run.
        }
    }
}
