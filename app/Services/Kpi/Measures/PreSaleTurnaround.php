<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiMeasure;
use App\Enums\ServiceTicketType;
use App\Models\DocumentStatusHistory;
use App\Models\ServiceTicket;
use App\Services\Kpi\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * T5 — pre-sale test turnaround (addendum §1): pre-sale tickets whose last → ready row ("Testni yakunlash") falls in the
 * month, credited to the user of that row. Time = working hours from the ticket's opening (the goods receipt approval)
 * to that row; the review is silent on waiting, so time in awaiting_parts / awaiting_approval is left out as for T1. A
 * hit = within crm.kpi.measures.pre_sale_turnaround.sla_hours. Beside it: the company's sold_during_test events of the
 * month (target 0), on every technician's row.
 */
class PreSaleTurnaround extends BaseMeasure
{
    public function __construct(WorkingHours $hours, private FinishedTickets $tickets)
    {
        parent::__construct($hours);
    }

    public function measure(): KpiMeasure
    {
        return KpiMeasure::PreSaleTurnaround;
    }

    public function compute(string $period): array
    {
        $sla = $this->slaHours();
        $result = [];

        foreach ($this->tickets->forPeriod($period, [ServiceTicketType::PreSale->value]) as ['ticket' => $ticket, 'ready' => $ready, 'rows' => $rows]) {
            $start = CarbonImmutable::instance($ticket->created_at);
            $end = CarbonImmutable::instance($ready->created_at);
            [$hours, $waiting] = $this->tickets->hoursWithoutWaiting($rows, $start, $end);
            $hit = $hours <= $sla;

            self::add($result, (int) $ready->user_id, FinishedTickets::item($ticket, $hit ? 'on_time' : 'late', $start, $end, [
                'value' => round($hours, 2), 'value_unit' => 'hours', 'waiting_excluded' => $waiting > 0,
            ]), $hit, value: $hours);
        }

        [$from, $to] = self::bounds($period);
        $sold = DocumentStatusHistory::query()->where('documentable_type', (new ServiceTicket)->getMorphClass())
            ->where('event', DocumentHistoryEvent::SoldDuringTest->value)->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();

        foreach ($this->team(self::blank()) as $userId => $blank) {
            $result[$userId] ??= $blank;
            $result[$userId]['control']['sold_during_test'] = $sold;
        }

        return self::finish($result);
    }
}
