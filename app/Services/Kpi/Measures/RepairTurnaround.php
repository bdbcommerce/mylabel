<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Services\Kpi\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * T1 — repair turnaround (addendum §1): workshop repairs (type repair, warranty / paid / internal alike) whose last
 * → ready row falls in the month, resolution repaired / not repairable / replaced; credited to the user of that row. Time
 * = working hours from the first new → diagnosing row (the personal clock, addendum default; intake when there is none)
 * to that → ready row, minus every interval in awaiting_approval and awaiting_parts. A hit = within
 * crm.kpi.measures.repair_turnaround.sla_hours. Tickets the client declined are left out (counted in the footer); their
 * diagnosis speed (intake → estimate sent, median working hours) is a control figure.
 */
class RepairTurnaround extends BaseMeasure
{
    public function __construct(WorkingHours $hours, private FinishedTickets $tickets)
    {
        parent::__construct($hours);
    }

    public function measure(): KpiMeasure
    {
        return KpiMeasure::RepairTurnaround;
    }

    public function compute(string $period): array
    {
        $sla = $this->slaHours();
        $timed = [ServiceResolution::Repaired, ServiceResolution::NotRepairable, ServiceResolution::Replaced];
        $result = [];
        $declined = [];

        foreach ($this->tickets->forPeriod($period, [ServiceTicketType::Repair->value]) as ['ticket' => $ticket, 'ready' => $ready, 'rows' => $rows]) {
            $userId = (int) $ready->user_id;

            if ($ticket->resolution === ServiceResolution::DeclinedByClient) {
                self::exclude($result, $userId, 'declined_by_client');

                if ($ticket->estimate_sent_at !== null) {
                    $declined[$userId][] = $this->hours->between($ticket->created_at, $ticket->estimate_sent_at);
                }

                continue;
            }

            if (! in_array($ticket->resolution, $timed, true)) {
                continue;
            }

            $diagnosing = $rows->first(fn ($row): bool => $row->from_status === ServiceTicketStatus::New->value && $row->to_status === ServiceTicketStatus::Diagnosing->value);
            $start = CarbonImmutable::instance($diagnosing?->created_at ?? $ticket->created_at);
            $end = CarbonImmutable::instance($ready->created_at);
            [$hours, $waiting] = $this->tickets->hoursWithoutWaiting($rows, $start, $end);
            $hit = $hours <= $sla;

            self::add($result, $userId, FinishedTickets::item($ticket, $hit ? 'on_time' : 'late', $start, $end, [
                'value' => round($hours, 2), 'value_unit' => 'hours', 'waiting_excluded' => $waiting > 0,
            ]), $hit, value: $hours);
        }

        foreach ($declined as $userId => $values) {
            sort($values);
            $n = count($values);
            $result[$userId] ??= self::blank();
            $result[$userId]['control']['declined_diagnosis_hours'] = round($n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2, 1);
        }

        return self::finish($result);
    }
}
