<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncTrigger;
use App\Services\OneC\OneCException;
use App\Services\OneC\ServicePartsSync;
use App\Services\OneC\SyncResult;

/**
 * The "Service parts → 1C" line (S14 R6): retries every closed ticket's unsent parts document whose back-off has
 * passed (scheduled every minute while any is due; "Sync now" first makes all of them due). 1C unreachable or a 5xx
 * stops the run; the rest wait for the next one.
 */
class ServicePartsPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private ServicePartsSync $sync) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $tickets = $subjectId !== null
            ? collect([$subjectId => $subjectId])
            : ServicePartsSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

        foreach ($tickets as $id => $number) {
            try {
                $result->count($this->sync->push((string) $id, SyncTrigger::Schedule));
            } catch (OneCException $exception) {
                if ($exception->httpStatus === null || $exception->httpStatus >= 500) {
                    throw $exception;
                }

                $result->fail((string) $number, $exception->getMessage());
            }
        }

        return $result;
    }
}
