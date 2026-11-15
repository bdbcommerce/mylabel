<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncTrigger;
use App\Services\OneC\InvoiceSync;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;

/**
 * The "Client invoices → 1C" line: retries every unsynced issued invoice whose back-off has passed (scheduled every
 * minute while any is due; "Sync now" first makes all of them due). Each is pushed by InvoiceSync, which logs it
 * and pushes a missing delivery / order first. 1C unreachable or a 5xx stops the run; the rest wait for the next one.
 */
class ClientInvoicesPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private InvoiceSync $invoiceSync) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $invoices = $subjectId !== null
            ? collect([$subjectId => $subjectId])
            : InvoiceSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

        foreach ($invoices as $id => $number) {
            try {
                $result->count($this->invoiceSync->push((string) $id, SyncTrigger::Schedule));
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
