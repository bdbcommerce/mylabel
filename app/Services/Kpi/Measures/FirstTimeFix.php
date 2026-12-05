<?php

namespace App\Services\Kpi\Measures;

use App\Enums\EquipmentOrigin;
use App\Enums\KpiMeasure;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\Equipment;
use App\Models\ServiceTicket;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiPeriods;
use Carbon\CarbonImmutable;

/**
 * T2 — first-time fix (addendum §1): the base month is crm.kpi.measures.first_time_fix.base_months_back months back
 * (so the 30 days have passed): repair and on-site tickets with a unit (equipment_id), resolution repaired, closed_at in
 * that month; credited to the user of the ticket's last → ready row. A miss = another repair / on-site ticket (not
 * cancelled) on the same unit opened within repeat_days after that closed_at. Tickets without a unit are outside it.
 * Beside it (control figures): the share of the base month's finished repairs marked not repairable, and the units
 * entered by hand without a product on tickets the person opened this month (a repeat may hide under a new serial).
 */
class FirstTimeFix extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::FirstTimeFix;
    }

    public static function baseMonth(string $period): string
    {
        $back = (int) (KpiMeasures::definition(KpiMeasure::FirstTimeFix)['base_months_back'] ?? 2);

        for ($i = 0; $i < $back; $i++) {
            $period = KpiPeriods::previous($period);
        }

        return $period;
    }

    public function compute(string $period): array
    {
        $base = self::baseMonth($period);
        [$from, $to] = self::bounds($base);
        $days = (int) (KpiMeasures::definition($this->measure())['repeat_days'] ?? 30);
        $types = [ServiceTicketType::Repair->value, ServiceTicketType::OnSite->value];
        $closed = ServiceTicket::query()->whereIn('type', $types)
            ->whereIn('resolution', [ServiceResolution::Repaired->value, ServiceResolution::NotRepairable->value])
            ->where('closed_at', '>=', $from)->where('closed_at', '<', $to)
            ->with('company:id,legal_name,short_name')->get();
        $result = [];

        if ($closed->isNotEmpty()) {
            $readyUsers = FinishedTickets::statusRows((new ServiceTicket)->getMorphClass(), $closed->pluck('id')->all())
                ->map(fn ($rows) => $rows->where('to_status', ServiceTicketStatus::Ready->value)->last()?->user_id);
            $repeats = ServiceTicket::query()->whereIn('type', $types)->where('status', '!=', ServiceTicketStatus::Cancelled->value)
                ->whereIn('equipment_id', $closed->pluck('equipment_id')->filter()->unique()->all())
                ->where('created_at', '>', $from)->where('created_at', '<', $to->addDays($days + 1))
                ->get(['id', 'number', 'equipment_id', 'created_at'])->groupBy('equipment_id');
            $notRepairable = [];

            foreach ($closed as $ticket) {
                $userId = $readyUsers->get($ticket->id);

                if ($userId === null) {
                    continue;
                }

                $isRepair = $ticket->type === ServiceTicketType::Repair;

                if ($isRepair) {
                    $notRepairable[$userId] ??= [0, 0];
                    $notRepairable[$userId][1]++;
                    $notRepairable[$userId][0] += $ticket->resolution === ServiceResolution::NotRepairable ? 1 : 0;
                }

                if ($ticket->resolution !== ServiceResolution::Repaired || $ticket->equipment_id === null) {
                    continue;
                }

                $closedAt = CarbonImmutable::instance($ticket->closed_at);
                $repeat = $repeats->get($ticket->equipment_id, collect())->first(fn (ServiceTicket $other): bool => $other->id !== $ticket->id
                    && $other->created_at->gt($closedAt) && $other->created_at->lte($closedAt->addDays($days)));
                $hit = $repeat === null;

                self::add($result, (int) $userId, FinishedTickets::item($ticket, $hit ? 'fixed' : 'came_back', $ticket->closed_at, $repeat?->created_at, [
                    'title' => $repeat !== null ? $repeat->number : null,
                ]), $hit);
            }

            foreach ($notRepairable as $userId => [$marked, $all]) {
                $result[$userId] ??= self::blank();
                $result[$userId]['control']['not_repairable_rate'] = $all > 0 ? round($marked * 100 / $all, 1) : null;
            }
        }

        // Units entered by hand without a product on tickets opened this month (counted for whoever opened the ticket).
        [$monthFrom, $monthTo] = self::bounds($period);
        $manual = ServiceTicket::query()->whereNotNull('equipment_id')->whereNotNull('created_by')
            ->where('created_at', '>=', $monthFrom)->where('created_at', '<', $monthTo)
            ->whereIn('equipment_id', Equipment::query()->whereNull('product_id')->where('origin', EquipmentOrigin::Manual->value)
                ->where('created_at', '>=', $monthFrom)->where('created_at', '<', $monthTo)->select('id'))
            ->get(['equipment_id', 'created_by'])->unique('equipment_id')->countBy('created_by');

        foreach ($this->team(self::blank()) as $userId => $blank) {
            $result[$userId] ??= $blank;
            $result[$userId]['control']['manual_units'] = (int) ($manual[$userId] ?? 0);
        }

        foreach ($result as $userId => $row) {
            $result[$userId]['base_month'] = $base;
        }

        return self::finish($result);
    }
}
