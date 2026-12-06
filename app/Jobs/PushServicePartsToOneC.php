<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\OneCException;
use App\Services\OneC\ServicePartsSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Send one closed ticket's "service parts used" document to 1C (ServicePartsSync::push). A failure is recorded with its
 * back-off on the ticket; the every-minute "Service parts → 1C" run retries it when due, so this job never retries.
 */
class PushServicePartsToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public string $ticketId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->ticketId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-service-parts:{$this->ticketId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(ServicePartsSync $sync): void
    {
        try {
            $sync->push($this->ticketId);
        } catch (OneCException) {
            // Recorded on the ticket and in integration_logs; retried by the scheduled Service parts → 1C run.
        }
    }
}
