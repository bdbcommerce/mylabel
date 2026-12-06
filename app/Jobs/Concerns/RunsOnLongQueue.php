<?php

namespace App\Jobs\Concerns;

/**
 * Jobs that can run for minutes (1C runs and pushes with their timeouts and retries, the supplier-invoice reader,
 * product drawings, e-documents) go to the "long" queue, worked by its own scheduled `queue:work` (routes/console.php)
 * on the database_long connection, whose retry_after outlasts the longest job timeout. Short jobs (Telegram notices,
 * KPI evaluation) stay on "default", so a long job never holds them up. With another driver (sync in tests, a local
 * queue) the job keeps that driver and only the queue name changes.
 */
trait RunsOnLongQueue
{
    protected function onLongQueue(): void
    {
        if (config('queue.default') === 'database') {
            $this->onConnection('database_long');
        }

        $this->onQueue('long');
    }
}
