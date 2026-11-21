<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncTrigger;
use App\Services\OneC\OneCException;
use App\Services\OneC\SupplierInvoiceSync;
use App\Services\OneC\SyncResult;

/**
 * The "Supplier invoices → 1C" line (CRM → 1C, S13): retries every unsynced approved invoice whose back-off has passed
 * (scheduled every minute while any is due; "Sync now" first makes all of them due). Each is pushed once by
 * SupplierInvoiceSync, which pushes a missing PO / receipt first. 1C unreachable or a 5xx stops the run; the rest wait
 * for the next one.
 */
class SupplierInvoicesPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private SupplierInvoiceSync $invoiceSync) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $invoices = $subjectId !== null
            ? collect([$subjectId => $subjectId])
            : SupplierInvoiceSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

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
