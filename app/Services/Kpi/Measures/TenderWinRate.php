<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\TenderStatus;
use App\Models\DocumentStatusHistory;
use App\Models\Tender;
use App\Services\Kpi\KpiPeriods;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tender win rate (addendum §6, N2; information only, never scored): per tenders.manager_id, won ÷ (won + lost) by
 * count, in the month of the tender's latest won / lost status row; the amount rate (by tenders.amount) is a second
 * figure. A tender counts by its state now (a closed month keeps what it showed at close); cancelled tenders and a
 * reopened tender whose last result is outside the month are not counted.
 */
class TenderWinRate implements MeasureCalculator
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::TenderWinRate;
    }

    public function compute(string $period): array
    {
        $type = (new Tender)->getMorphClass();
        $results = [TenderStatus::Won->value, TenderStatus::Lost->value];
        $rows = DocumentStatusHistory::query()->where('documentable_type', $type)
            ->whereIn('to_status', $results)
            ->where(fn (Builder $query) => $query->whereNull('from_status')->orWhereColumn('from_status', '!=', 'to_status'))
            ->orderBy('id')->get(['id', 'documentable_id', 'to_status', 'created_at'])
            ->keyBy('documentable_id')
            ->filter(fn (DocumentStatusHistory $row): bool => $row->created_at->gte(KpiPeriods::start($period)) && $row->created_at->lt(KpiPeriods::end($period)));

        if ($rows->isEmpty()) {
            return [];
        }

        $tenders = Tender::query()->whereKey($rows->keys()->all())->whereIn('status', $results)->whereNotNull('manager_id')
            ->with('company:id,legal_name,short_name')
            ->get(['id', 'title', 'platform', 'external_ref', 'company_id', 'manager_id', 'status', 'amount']);
        $result = [];

        foreach ($tenders as $tender) {
            $userId = (int) $tender->manager_id;
            $result[$userId] ??= ['numerator' => 0.0, 'denominator' => 0.0, 'count' => 0, 'hits' => 0, 'items' => [], 'excluded' => [],
                'control' => ['amount_won' => 0.0, 'amount_all' => 0.0]];
            $won = $tender->status === TenderStatus::Won;
            $amount = $tender->amount !== null ? (float) $tender->amount : null;

            $result[$userId]['denominator']++;
            $result[$userId]['count']++;
            $result[$userId]['control']['amount_all'] += (float) $amount;

            if ($won) {
                $result[$userId]['numerator']++;
                $result[$userId]['hits']++;
                $result[$userId]['control']['amount_won'] += (float) $amount;
            }

            $result[$userId]['items'][] = [
                'type' => $type, 'id' => (string) $tender->id, 'number' => $tender->external_ref,
                'title' => $tender->title, 'platform' => $tender->platform,
                'client' => $tender->company?->short_name ?: $tender->company?->legal_name,
                'date' => $rows[$tender->id]->created_at->toDateString(), 'date2' => null,
                'result' => $won ? 'won' : 'lost', 'value' => $amount, 'hit' => $won,
            ];
        }

        foreach ($result as $userId => $entry) {
            $all = $entry['control']['amount_all'];
            $result[$userId]['control']['amount_rate'] = $all > 0 ? $entry['control']['amount_won'] * 100 / $all : null;
        }

        return $result;
    }
}
