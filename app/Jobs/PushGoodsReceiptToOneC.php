<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\GoodsReceiptSync;
use App\Services\OneC\OneCException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Send one approved goods receipt to 1C (GoodsReceiptSync::push). A failure is recorded with its back-off on
 * the receipt; the every-minute "Goods receipts → 1C" run retries it when due, so this job itself never retries.
 */
class PushGoodsReceiptToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public string $receiptId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->receiptId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-goods-receipt:{$this->receiptId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(GoodsReceiptSync $goodsReceiptSync): void
    {
        try {
            $goodsReceiptSync->push($this->receiptId);
        } catch (OneCException) {
            // Recorded on the receipt and in integration_logs; retried by the scheduled Goods receipts → 1C run.
        }
    }
}
