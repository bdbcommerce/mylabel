<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\OfferSync;
use App\Services\OneC\OneCException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Push one offer's current version to 1C (OfferSync::push). One queued job per offer: further changes while it
 * waits are coalesced into it (it reads the offer when it runs). A failure is recorded with its back-off on the
 * offer; the every-minute "Offers → 1C" run retries it when due, so this job itself never retries.
 */
class PushOfferToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public string $offerId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->offerId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-offer:{$this->offerId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(OfferSync $offerSync): void
    {
        try {
            $offerSync->push($this->offerId);
        } catch (OneCException) {
            // Recorded on the offer and in integration_logs; retried by the scheduled Offers → 1C run.
        }
    }
}
