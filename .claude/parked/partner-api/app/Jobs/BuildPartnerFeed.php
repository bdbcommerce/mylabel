<?php

namespace App\Jobs;

use App\Models\PartnerFeed;
use App\Services\PartnerApi\PartnerFeedGenerator;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuild one partner's JSON file (the daily 06:00 run, partner-feeds:rebuild). Unique per partner while queued.
 * A partner removed meanwhile is skipped.
 */
class BuildPartnerFeed implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    /**
     * Seconds the "already queued" lock lasts if a worker dies before running the job.
     */
    public int $uniqueFor = 3600;

    public function __construct(public int $partnerFeedId) {}

    public function uniqueId(): string
    {
        return (string) $this->partnerFeedId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(PartnerFeedGenerator $generator): void
    {
        $feed = PartnerFeed::find($this->partnerFeedId);

        if ($feed !== null) {
            $generator->generate($feed);
        }
    }
}
