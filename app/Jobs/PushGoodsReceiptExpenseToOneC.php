<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\GoodsReceiptExpenseSync;
use App\Services\OneC\OneCException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Send one approved receipt expense to 1C (GoodsReceiptExpenseSync::push). A failure is recorded with its back-off on
 * the expense; the every-minute "Goods receipts → 1C" run retries it when due, so this job itself never retries.
 */
class PushGoodsReceiptExpenseToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public int $expenseId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return (string) $this->expenseId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-gr-expense:{$this->expenseId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(GoodsReceiptExpenseSync $expenseSync): void
    {
        try {
            $expenseSync->push($this->expenseId);
        } catch (OneCException) {
            // Recorded on the expense and in integration_logs; retried by the scheduled Goods receipts → 1C run.
        }
    }
}
