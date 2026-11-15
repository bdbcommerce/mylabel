<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncTrigger;
use App\Services\OneC\DeliverySync;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;

/**
 * The "Shipments → 1C" line: retries every unsynced completed delivery whose back-off has passed (scheduled every
 * minute while any is due; "Sync now" first makes all of them due). Each is pushed by DeliverySync, which logs it
 * and pushes a missing order first. 1C unreachable or a 5xx stops the run; the rest wait for the next one.
 */
class DeliveriesPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private DeliverySync $deliverySync) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $deliveries = $subjectId !== null
            ? collect([$subjectId => $subjectId])
            : DeliverySync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

        foreach ($deliveries as $id => $number) {
            try {
                $result->count($this->deliverySync->push((string) $id, SyncTrigger::Schedule));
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
