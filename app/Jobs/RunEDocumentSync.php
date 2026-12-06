<?php

namespace App\Jobs;

use App\Enums\SyncTrigger;
use App\Jobs\Concerns\RunsOnLongQueue;
use App\Models\User;
use App\Services\EDocuments\EDocumentSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * One e-document poll (S13b, every 15 minutes while an operator is configured, or "Sync now" on the sync page).
 * Unique while queued and never two at once; a failed run is not retried, the next one picks it up.
 */
class RunEDocumentSync implements ShouldBeUnique, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $timeout = 900;

    public int $uniqueFor = 3600;

    public function __construct(public SyncTrigger $trigger = SyncTrigger::Schedule, public ?int $userId = null)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return 'e-documents';
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('e-documents-sync'))->dontRelease()->expireAfter($this->timeout + 60)];
    }

    public function handle(EDocumentSync $sync): void
    {
        if (! $sync->isConfigured()) {
            return;
        }

        $sync->run($this->trigger, $this->userId !== null ? User::find($this->userId) : null);
    }
}
