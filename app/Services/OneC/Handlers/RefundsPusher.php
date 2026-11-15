<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncTrigger;
use App\Services\OneC\OneCException;
use App\Services\OneC\RefundSync;
use App\Services\OneC\SyncResult;

/**
 * The "Refunds → 1C" line: retries every unsynced requested refund whose back-off has passed (scheduled every
 * minute while any is due; "Sync now" first makes all of them due). Each is pushed by RefundSync, which logs it
 * 1C unreachable or a 5xx stops the run; the rest wait for the next one.
 */
class RefundsPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private RefundSync $refundSync) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $refunds = $subjectId !== null
            ? collect([$subjectId => $subjectId])
            : RefundSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

        foreach ($refunds as $id => $number) {
            try {
                $result->count($this->refundSync->push((string) $id, SyncTrigger::Schedule));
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
