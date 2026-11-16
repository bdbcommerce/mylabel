<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncTrigger;
use App\Services\OneC\OneCException;
use App\Services\OneC\PurchaseOrderSync;
use App\Services\OneC\SyncResult;

/**
 * The "Purchase orders → 1C" line (CRM → 1C, S12 G27, C3): retries every unsynced approved PO whose back-off has
 * passed (scheduled every minute while any is due; "Sync now" first makes all of them due). Each is pushed by
 * PurchaseOrderSync (create, or the whole document again after a re-approval; never a status, cancel or close),
 * which logs it and creates a missing supplier in 1C first. 1C unreachable or a 5xx stops the run; the rest wait
 * for the next one.
 */
class PurchaseOrdersPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private PurchaseOrderSync $purchaseOrderSync) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $purchaseOrders = $subjectId !== null
            ? collect([$subjectId => $subjectId])
            : PurchaseOrderSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

        foreach ($purchaseOrders as $id => $number) {
            try {
                $result->count($this->purchaseOrderSync->push((string) $id, SyncTrigger::Schedule));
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
