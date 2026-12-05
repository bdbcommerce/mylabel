<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Models\DocumentStatusHistory;
use App\Models\Offer;

/**
 * O4 — website request handling (original review §2.2): website draft offers sent this month (their first
 * draft → sent row), credited to the user who sent them; a hit = sent within crm.kpi.measures.website_requests.sla_hours
 * working hours of the request (the offer's creation). Website form leads are not part of it: operators take no leads
 * (user 2026-11-27 T4). A request not sent yet has nobody to credit and is not listed.
 */
class WebsiteRequests extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::WebsiteRequests;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $sent = DocumentStatusHistory::query()->where('documentable_type', (new Offer)->getMorphClass())
            ->where('from_status', OfferStatus::Draft->value)->where('to_status', OfferStatus::Sent->value)->whereNotNull('user_id')
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->whereIn('documentable_id', Offer::withTrashed()->where('source', OfferSource::Website)->select('id'))
            ->orderBy('id')->get(['documentable_id', 'user_id', 'created_at'])->unique('documentable_id')->keyBy('documentable_id');

        if ($sent->isEmpty()) {
            return [];
        }

        $offers = Offer::withTrashed()->whereKey($sent->keys()->all())->with('company:id,legal_name,short_name')
            ->get(['id', 'number', 'company_id', 'created_at'])->keyBy('id');
        $sla = $this->slaHours();
        $result = [];

        foreach ($sent as $offerId => $row) {
            $offer = $offers->get($offerId);

            if ($offer === null) {
                continue;
            }

            $hours = $this->hours->between($offer->created_at, $row->created_at);
            $hit = $hours <= $sla;
            self::add($result, (int) $row->user_id, [
                'type' => $offer->getMorphClass(), 'id' => (string) $offer->id, 'number' => $offer->number,
                'client' => $offer->company?->short_name ?: $offer->company?->legal_name,
                'date' => self::day($offer->created_at), 'date2' => self::day($row->created_at),
                'result' => $hit ? 'on_time' : 'late', 'value' => round($hours, 2), 'value_unit' => 'hours',
            ], $hit, value: $hours);
        }

        return self::finish($result);
    }
}
