<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncTrigger;
use App\Services\OneC\ContractSync;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;

/**
 * The "Contracts → 1C" line: retries every unsynced sales contract whose back-off has passed (scheduled every
 * minute while any is due; "Sync now" first makes all of them due). Each contract is pushed by ContractSync,
 * which logs it. 1C unreachable or a 5xx stops the run; the rest wait for the next one.
 */
class SalesContractsPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private ContractSync $contractSync) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $contracts = $subjectId !== null
            ? collect([(int) $subjectId => $subjectId])
            : ContractSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

        foreach ($contracts as $id => $number) {
            try {
                $result->count($this->contractSync->push((int) $id, SyncTrigger::Schedule));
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
