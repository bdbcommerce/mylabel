<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Models\KpiMonth;
use App\Services\Kpi\KpiPeriods;
use Carbon\CarbonImmutable;

/**
 * F5 — month close on time (original review §2.3): the KPI month before this one is closed by working day 5 of this
 * month (KpiPeriods::closeDeadline). One item: closed in time = hit; closed late, or still open after the deadline =
 * miss; still open before the deadline = no item yet. Months before the KPI start have no item. A team figure
 * credited to every finance user.
 */
class MonthCloseOnTime extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::MonthClose;
    }

    public function compute(string $period): array
    {
        $previous = KpiPeriods::previous($period);
        $first = KpiPeriods::firstPeriod();

        if ($first === null || $previous < $first || KpiPeriods::isBeforeStart($previous)) {
            return [];
        }

        $deadline = KpiPeriods::closeDeadline($previous)->toDateString();
        $closedAt = KpiMonth::query()->where('period', $previous)->value('closed_at');
        $closedDay = $closedAt !== null ? self::day(CarbonImmutable::parse($closedAt, config('app.timezone'))) : null;

        if ($closedDay === null && self::asOf($period)->toDateString() <= $deadline) {
            return [];
        }

        $hit = $closedDay !== null && $closedDay <= $deadline;
        $row = self::blank();
        $row['numerator'] = $hit ? 1.0 : 0.0;
        $row['denominator'] = 1.0;
        $row['count'] = 1;
        $row['hits'] = $hit ? 1 : 0;
        $row['items'][] = [
            'type' => 'kpi_month', 'id' => $previous, 'number' => $previous, 'client' => null,
            'date' => $deadline, 'date2' => $closedDay, 'result' => $hit ? 'on_time' : ($closedDay === null ? 'open' : 'late'),
            'value' => null, 'hit' => $hit,
        ];
        unset($row['values']);

        return $this->team($row);
    }
}
