<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiMeasure;
use App\Enums\OfferStatus;
use App\Models\DocumentStatusHistory;
use App\Models\Offer;
use App\Models\Tender;
use App\Services\Kpi\KpiPeriods;
use Carbon\CarbonImmutable;

/**
 * S4 — offer win rate by value (original review §2.1; addendum §6): Σ total of the manager's offers sent in the
 * rolling window (this month and the months before it, crm.kpi.measures.offer_win_rate.rolling_months) that are
 * accepted ÷ Σ total of those offers. Sent = the offer's first → sent status row; accepted = its current status (a
 * closed month keeps what it showed at close). Every offer ever linked to a tender (tenders.offer_id now, or an
 * offer_id in a tender's offer_linked / offer_unlinked history) is left out of both sides. Credited to
 * offers.manager_id.
 */
class OfferWinRate implements MeasureCalculator
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::OfferWinRate;
    }

    public function compute(string $period): array
    {
        $months = max(1, (int) config('crm.kpi.measures.offer_win_rate.rolling_months', 3));
        $from = KpiPeriods::start($period)->subMonths($months - 1);
        $to = KpiPeriods::end($period);

        $sentAt = DocumentStatusHistory::query()
            ->where('documentable_type', (new Offer)->getMorphClass())
            ->where('to_status', OfferStatus::Sent->value)
            ->where(fn ($query) => $query->whereNull('from_status')->orWhere('from_status', '!=', OfferStatus::Sent->value))
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw('documentable_id, min(created_at) as sent_at')->groupBy('documentable_id')
            ->pluck('sent_at', 'documentable_id');

        if ($sentAt->isEmpty()) {
            return [];
        }

        $tenderOffers = $this->tenderOfferIds();
        $offers = Offer::withTrashed()->whereKey($sentAt->keys()->all())->whereNotNull('manager_id')
            ->with('company:id,legal_name,short_name')
            ->get(['id', 'number', 'manager_id', 'company_id', 'status', 'total']);
        $result = [];

        foreach ($offers as $offer) {
            $userId = (int) $offer->manager_id;
            $result[$userId] ??= ['numerator' => 0.0, 'denominator' => 0.0, 'count' => 0, 'hits' => 0, 'items' => [], 'excluded' => [], 'control' => []];

            if (isset($tenderOffers[$offer->id])) {
                $result[$userId]['excluded']['tender_offer'] = ($result[$userId]['excluded']['tender_offer'] ?? 0) + 1;

                continue;
            }

            $won = $offer->status === OfferStatus::Accepted;
            $value = (float) $offer->total;
            $result[$userId]['denominator'] += $value;
            $result[$userId]['count']++;

            if ($won) {
                $result[$userId]['numerator'] += $value;
                $result[$userId]['hits']++;
            }

            $result[$userId]['items'][] = [
                'type' => $offer->getMorphClass(), 'id' => (string) $offer->id, 'number' => $offer->number,
                'client' => $offer->company?->short_name ?: $offer->company?->legal_name,
                'date' => CarbonImmutable::parse($sentAt[$offer->id], config('app.timezone'))->toDateString(), 'date2' => null,
                'result' => match ($offer->status) {
                    OfferStatus::Accepted => 'accepted',
                    OfferStatus::Rejected => 'rejected',
                    OfferStatus::Expired => 'expired',
                    default => 'waiting',
                },
                'value' => $value, 'hit' => $won,
            ];
        }

        return $result;
    }

    /**
     * Offers ever linked to a tender (current link or history meta), as a set.
     *
     * @return array<string, true>
     */
    private function tenderOfferIds(): array
    {
        $ids = Tender::query()->whereNotNull('offer_id')->pluck('offer_id')->map(fn ($id): string => (string) $id)->all();

        DocumentStatusHistory::query()
            ->where('documentable_type', (new Tender)->getMorphClass())
            ->whereIn('event', [DocumentHistoryEvent::OfferLinked->value, DocumentHistoryEvent::OfferUnlinked->value])
            ->pluck('meta')
            ->each(function ($meta) use (&$ids): void {
                $meta = is_array($meta) ? $meta : (json_decode((string) $meta, true) ?: []);

                if (filled($meta['offer_id'] ?? null)) {
                    $ids[] = (string) $meta['offer_id'];
                }
            });

        return array_fill_keys($ids, true);
    }
}
