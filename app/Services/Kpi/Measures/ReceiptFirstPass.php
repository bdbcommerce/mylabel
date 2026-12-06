<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiMeasure;
use App\Models\DocumentStatusHistory;
use App\Models\GoodsReceipt;

/**
 * P3 — receipt first-pass approval (original review §2.6): goods receipts approved (posted) in the month, credited to
 * the person who submitted them (else the creator); a hit = no admin "Return" (history event returned) on the receipt
 * before its approval. A receipt cancelled after posting still counts: its approval happened.
 */
class ReceiptFirstPass extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::ReceiptFirstPass;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $receipts = GoodsReceipt::query()->whereNotNull('approved_at')->where('approved_at', '>=', $from)->where('approved_at', '<', $to)
            ->with(['company:id,legal_name,short_name', 'purchaseOrder:id,number'])->get();

        if ($receipts->isEmpty()) {
            return [];
        }

        $returned = DocumentStatusHistory::query()->where('documentable_type', (new GoodsReceipt)->getMorphClass())
            ->whereIn('documentable_id', $receipts->pluck('id')->all())->where('event', DocumentHistoryEvent::Returned->value)
            ->get(['documentable_id', 'created_at'])->groupBy('documentable_id');
        $result = [];

        foreach ($receipts as $receipt) {
            $userId = $receipt->submitted_by ?? $receipt->created_by;

            if ($userId === null) {
                continue;
            }

            $returns = $returned->get((string) $receipt->id, collect())->filter(fn ($row): bool => $row->created_at->lte($receipt->approved_at))->count();
            $hit = $returns === 0;
            self::add($result, (int) $userId, [
                'type' => $receipt->getMorphClass(), 'id' => (string) $receipt->id, 'number' => $receipt->number, 'title' => $receipt->purchaseOrder?->number,
                'client' => $receipt->company?->short_name ?: $receipt->company?->legal_name,
                'date' => self::day($receipt->submitted_at), 'date2' => self::day($receipt->approved_at),
                'result' => $hit ? 'clean' : 'returned',
            ], $hit);
        }

        return self::finish($result);
    }
}
