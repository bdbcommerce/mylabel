<?php

namespace App\Services\Kpi\Measures;

use App\Models\User;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\WorkingHours;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Shared helpers for the S15a-2 part 2 measures: a blank row, adding a counted item, the month bounds, the working-
 * hours calendar, the median of time measures and the users a team measure is credited to.
 */
abstract class BaseMeasure implements MeasureCalculator
{
    public function __construct(protected WorkingHours $hours) {}

    /**
     * @param  array<string, float|int|null>  $control
     * @return array{numerator: float, denominator: float, count: int, hits: int, items: list<array<string, mixed>>, excluded: array<string, int>, control: array<string, float|int|null>, values: list<float>}
     */
    protected static function blank(array $control = []): array
    {
        return ['numerator' => 0.0, 'denominator' => 0.0, 'count' => 0, 'hits' => 0, 'items' => [], 'excluded' => [], 'control' => $control, 'values' => []];
    }

    /**
     * One counted item: the denominator grows by $weight (1 for a count), the numerator by it when $hit.
     *
     * @param  array<int, array<string, mixed>>  $result
     * @param  array<string, mixed>  $item
     */
    protected static function add(array &$result, int $userId, array $item, bool $hit, float $weight = 1.0, ?float $value = null): void
    {
        $result[$userId] ??= self::blank();
        $result[$userId]['denominator'] += $weight;
        $result[$userId]['count']++;

        if ($hit) {
            $result[$userId]['numerator'] += $weight;
            $result[$userId]['hits']++;
        }

        if ($value !== null) {
            $result[$userId]['values'][] = $value;
        }

        $result[$userId]['items'][] = $item + ['hit' => $hit];
    }

    /**
     * @param  array<int, array<string, mixed>>  $result
     */
    protected static function exclude(array &$result, int $userId, string $reason): void
    {
        $result[$userId] ??= self::blank();
        $result[$userId]['excluded'][$reason] = ($result[$userId]['excluded'][$reason] ?? 0) + 1;
    }

    /**
     * Adds `median` (of the item values) to every row and drops the raw values.
     *
     * @param  array<int, array<string, mixed>>  $result
     * @return array<int, array<string, mixed>>
     */
    protected static function finish(array $result): array
    {
        foreach ($result as $userId => $row) {
            $values = $row['values'] ?? [];
            sort($values);
            $n = count($values);
            $result[$userId]['median'] = $n === 0 ? null : ($n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
            unset($result[$userId]['values']);
        }

        return $result;
    }

    /**
     * A team measure: the same row for every user holding the measure's role(s).
     *
     * @param  array<string, mixed>  $row
     * @return array<int, array<string, mixed>>
     */
    protected function team(array $row): array
    {
        $roles = (array) (KpiMeasures::definition($this->measure())['roles'] ?? []);

        return User::query()->whereHas('roles', fn ($query) => $query->whereIn('name', $roles))->pluck('id')
            ->mapWithKeys(fn (int $id): array => [$id => $row])->all();
    }

    protected function slaHours(): float
    {
        return (float) (KpiMeasures::definition($this->measure())['sla_hours'] ?? $this->hours->dayLength());
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected static function bounds(string $period): array
    {
        return [KpiPeriods::start($period), KpiPeriods::end($period)];
    }

    /**
     * The month end, or now for the running month.
     */
    protected static function asOf(string $period): CarbonImmutable
    {
        $end = KpiPeriods::end($period);
        $now = CarbonImmutable::now(config('app.timezone'));

        return $now->lessThan($end) ? $now : $end;
    }

    protected static function day(?CarbonInterface $at): ?string
    {
        return $at?->copy()->setTimezone(config('app.timezone'))->toDateString();
    }
}
