<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\ContractSync;
use App\Services\OneC\OneCException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Create one sales contract in 1C (ContractSync::push). A failure is recorded with its back-off on the contract;
 * the every-minute "Contracts → 1C" run retries it when due, so this job itself never retries.
 */
class PushSalesContractToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public int $contractId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return (string) $this->contractId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-contract:{$this->contractId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(ContractSync $contractSync): void
    {
        try {
            $contractSync->push($this->contractId);
        } catch (OneCException) {
            // Recorded on the contract and in integration_logs; retried by the scheduled Contracts → 1C run.
        }
    }
}
