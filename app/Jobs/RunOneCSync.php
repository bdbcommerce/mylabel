<?php

namespace App\Jobs;

use App\Enums\OneCSyncType;
use App\Enums\SyncTrigger;
use App\Jobs\Concerns\RunsOnLongQueue;
use App\Models\User;
use App\Services\OneC\SyncRunner;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * One run of one 1C data type (scheduled, "Sync now" or per record). Unique per type (and record) while queued,
 * and never two runs of a type at once. The run itself is logged by SyncRunner; a failed run is not retried here,
 * the next scheduled run (or "Sync now") picks it up, while the HTTP client retries transient errors itself.
 */
class RunOneCSync implements ShouldBeUnique, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $timeout = 900;

    /**
     * Seconds the "already queued" lock lasts if a worker dies before running the job.
     */
    public int $uniqueFor = 3600;

    public function __construct(
        public OneCSyncType $type,
        public SyncTrigger $trigger = SyncTrigger::Schedule,
        public ?int $userId = null,
        public ?string $subjectId = null,
    ) {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->type->value.($this->subjectId !== null ? ":{$this->subjectId}" : '');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-sync:{$this->type->value}"))->dontRelease()->expireAfter($this->timeout + 60)];
    }

    public function handle(SyncRunner $runner): void
    {
        $runner->run($this->type, $this->trigger, $this->userId !== null ? User::find($this->userId) : null, $this->subjectId);
    }
}
