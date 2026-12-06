<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\OneCException;
use App\Services\OneC\RefundSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Send one requested refund to 1C as a refund request (RefundSync::push). A failure is recorded with its back-off on
 * the refund; the every-minute "Refunds → 1C" run retries it when due, so this job itself never retries.
 */
class PushRefundToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public string $refundId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->refundId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-refund:{$this->refundId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(RefundSync $refundSync): void
    {
        try {
            $refundSync->push($this->refundId);
        } catch (OneCException) {
            // Recorded on the refund and in integration_logs; retried by the scheduled Refunds → 1C run.
        }
    }
}
