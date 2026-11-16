<?php

namespace App\Services\OneC\Handlers;

use App\Enums\SyncTrigger;
use App\Services\OneC\GoodsReceiptExpenseSync;
use App\Services\OneC\GoodsReceiptSync;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;

/**
 * The "Goods receipts → 1C" line (CRM → 1C, S12 G30, C6, addendum §6): retries every unsynced approved receipt whose
 * back-off has passed, then every unsynced expense (scheduled every minute while any is due; "Sync now" first makes all
 * of them due). Receipts go through GoodsReceiptSync (once, after the PO; never a status or cancel), expenses through
 * GoodsReceiptExpenseSync (once each, after the receipt and the provider). 1C unreachable or a 5xx stops the run; the
 * rest wait for the next one.
 */
class GoodsReceiptsPusher implements SyncHandler
{
    private const BATCH = 200;

    public function __construct(private GoodsReceiptSync $receiptSync, private GoodsReceiptExpenseSync $expenseSync) {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;
        $receipts = $subjectId !== null
            ? collect([$subjectId => $subjectId])
            : GoodsReceiptSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('number', 'id');

        foreach ($receipts as $id => $number) {
            $this->attempt($result, (string) $number, fn (): string => $this->receiptSync->push((string) $id, SyncTrigger::Schedule));
        }

        if ($subjectId === null) {
            foreach (GoodsReceiptExpenseSync::dueQuery()->orderBy('sync_next_attempt_at')->limit(self::BATCH)->pluck('id') as $expenseId) {
                $this->attempt($result, "expense #{$expenseId}", fn (): string => $this->expenseSync->push((int) $expenseId, SyncTrigger::Schedule));
            }
        }

        return $result;
    }

    /**
     * @param  callable(): string  $push
     */
    private function attempt(SyncResult $result, string $label, callable $push): void
    {
        try {
            $result->count($push());
        } catch (OneCException $exception) {
            if ($exception->httpStatus === null || $exception->httpStatus >= 500) {
                throw $exception;
            }

            $result->fail($label, $exception->getMessage());
        }
    }
}
