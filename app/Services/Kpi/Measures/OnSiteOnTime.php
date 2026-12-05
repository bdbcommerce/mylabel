<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiMeasure;
use App\Enums\ServiceTicketType;
use App\Models\DocumentStatusHistory;
use App\Models\ServiceTicket;
use App\Services\Kpi\WorkingHours;

/**
 * T6 — on-site visits on time (addendum §1): on-site tickets with a scheduled time whose last → ready row falls in the
 * month, credited to the user of that row; a hit = that row's Tashkent day equals the (latest) scheduled_at day. Visits
 * without a scheduled time are left out (footer). Beside it: the visits' rescheduled events (who caused a reschedule is
 * not recorded). Information only for its first 3 months, as every new measure.
 */
class OnSiteOnTime extends BaseMeasure
{
    public function __construct(WorkingHours $hours, private FinishedTickets $tickets)
    {
        parent::__construct($hours);
    }

    public function measure(): KpiMeasure
    {
        return KpiMeasure::OnSiteOnTime;
    }

    public function compute(string $period): array
    {
        $done = $this->tickets->forPeriod($period, [ServiceTicketType::OnSite->value]);

        if ($done->isEmpty()) {
            return [];
        }

        $reschedules = DocumentStatusHistory::query()->where('documentable_type', (new ServiceTicket)->getMorphClass())
            ->whereIn('documentable_id', $done->map(fn (array $entry): string => (string) $entry['ticket']->id)->all())
            ->where('event', DocumentHistoryEvent::Rescheduled->value)->get(['documentable_id'])->countBy('documentable_id');
        $result = [];

        foreach ($done as ['ticket' => $ticket, 'ready' => $ready]) {
            $userId = (int) $ready->user_id;

            if ($ticket->scheduled_at === null) {
                self::exclude($result, $userId, 'no_scheduled_time');

                continue;
            }

            $hit = self::day($ready->created_at) === self::day($ticket->scheduled_at);
            self::add($result, $userId, FinishedTickets::item($ticket, $hit ? 'on_time' : 'other_day', $ticket->scheduled_at, $ready->created_at), $hit);
            $result[$userId]['control']['reschedules'] = ($result[$userId]['control']['reschedules'] ?? 0) + (int) ($reschedules[$ticket->id] ?? 0);
        }

        return self::finish($result);
    }
}
