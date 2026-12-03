<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;

/**
 * One computed KPI measure (S15a-2). compute() returns, per credited user, the figure and the items behind it:
 *  - numerator / denominator: the amounts (or counts) the percentage is made of; fact = numerator ÷ denominator × 100
 *    (null when the denominator is 0);
 *  - items: one compact row per counted record, as the "Tarkibi" list shows it (spec §13.3 / §13.6):
 *    {type: morph alias, id, number, client, date, date2, result, value, hit}; `hit` = the record is in the numerator;
 *  - excluded: records left out by a rule, as {reason code => count} (spec K46: not listed, counted in the footer);
 *  - control: plain control figures {code => value} (spec K37), never scored.
 */
interface MeasureCalculator
{
    public function measure(): KpiMeasure;

    /**
     * @return array<int, array{numerator: float, denominator: float, count: int, hits: int, items: list<array<string, mixed>>, excluded: array<string, int>, control: array<string, float|int|null>}>
     */
    public function compute(string $period): array;
}
