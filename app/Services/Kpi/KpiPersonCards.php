<?php

namespace App\Services\Kpi;

use App\Enums\KpiCode;

/**
 * What the KPI cards show for one person (S15a spec §3, §4.1, K16, review §4.1): sales manager = scored cards + total;
 * technician = their measures + the service card (plain until T1 and T2 are scored, S15a-2 part 3) + a "not yet" total
 * card until then, the total card after; anyone else with a fact =
 * fact-only card(s). Built from one person row of KpiScoring (live or snapshot); a person missing from the row set
 * gets the role's codes with no fact and no plan.
 */
class KpiPersonCards
{
    /**
     * @param  array<string, mixed>|null  $row  KpiScoring people[] row
     * @param  list<string>  $roles
     * @return array{kind: string, cards: list<array{code: string, kpi: array<string, mixed>, mode: string}>, total: ?float, formula: ?string, total_state: string, no_plan: list<string>}
     */
    public static function build(?array $row, array $roles): array
    {
        $roles = $row['roles'] ?? $roles;
        $isSales = in_array('sales-manager', $roles, true);
        $isTech = in_array('technical-service', $roles, true);
        $kpis = (array) ($row['kpis'] ?? []);
        $defaults = array_merge(
            $isSales ? [KpiCode::SalesRevenue->value, KpiCode::NewPayingClients->value] : [],
            $isTech ? [KpiCode::ServiceRevenue->value] : [],
        );

        foreach ($defaults as $code) {
            $kpis[$code] ??= ['fact' => 0, 'plan' => null, 'achievement' => null, 'score' => null,
                'mode' => $isSales && $code !== KpiCode::ServiceRevenue->value ? 'scored' : 'plain', 'weight' => null, 'plan_changes' => []];
        }

        $order = array_map(fn (KpiCode $code): string => $code->value, KpiCode::cases());
        uksort($kpis, fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));

        $cards = [];

        foreach ($kpis as $code => $kpi) {
            $mode = match (true) {
                ($kpi['mode'] ?? 'plain') === 'scored' => 'scored',
                $code === KpiCode::ServiceRevenue->value && $isTech, ($kpi['plan'] ?? null) !== null => 'plain',
                default => 'fact',
            };
            $cards[] = ['code' => (string) $code, 'kpi' => $kpi, 'mode' => $mode];
        }

        $kind = match (true) {
            $isSales => 'sales',
            $isTech => 'tech',
            // S15a-2 part 2: operator / finance / courier: their measures (a courier also has the D2 plan card).
            array_intersect($roles, ['operator', 'finance', 'delivery']) !== [] => 'measures',
            $cards !== [] => 'fact',
            // Review minor 8: a role with measures only (no plan KPI) still gets its cards.
            (array) ($row['measures'] ?? []) !== [] => 'measures',
            default => 'none',
        };

        // S15a-2: computed measures (K36): the tender win rate (target type info) is a control row, never a card.
        $weights = self::roleWeights($roles);
        $measures = [];
        $control = [];

        foreach ((array) ($row['measures'] ?? []) as $code => $measure) {
            $measure = (array) $measure + ['code' => (string) $code];

            if (($measure['type'] ?? 'info') === 'info') {
                $control[] = ['code' => (string) $code, 'kind' => 'measure', 'measure' => $measure];
            } else {
                $measures[] = $measure;
            }

            foreach (self::controlFigures((array) ($measure['control'] ?? [])) as $key => $value) {
                $control[] = ['code' => $key, 'kind' => 'figure', 'value' => $value, 'format' => self::controlFormat($key)];
            }
        }

        // Order (K36): plan KPIs and measures that are scored (not information only), by configured weight; then the
        // information-only measures, by weight. The sort is stable, so equal weights keep the registry order.
        $entries = array_merge(
            array_map(fn (array $card): array => ['kind' => 'plan', 'code' => $card['code'], 'card' => $card, 'info' => false], $cards),
            array_map(fn (array $measure): array => ['kind' => 'measure', 'code' => $measure['code'], 'measure' => $measure, 'info' => (bool) ($measure['info_only'] ?? false)], $measures),
        );
        usort($entries, fn (array $a, array $b): int => [$a['info'], -($weights[$a['code']] ?? 0)] <=> [$b['info'], -($weights[$b['code']] ?? 0)]);
        $infoMeasures = array_values(array_filter($measures, fn (array $measure): bool => (bool) ($measure['info_only'] ?? false)));
        $infoUntil = collect($infoMeasures)->pluck('info_until')->filter()->min();

        $scored = array_values(array_filter($cards, fn (array $card): bool => $card['mode'] === 'scored'));
        $total = isset($row['total']) ? (float) $row['total'] : null;
        $noPlan = array_values(array_map(fn (array $card): string => $card['code'], array_filter($scored, fn (array $card): bool => ($card['kpi']['plan'] ?? null) === null)));
        // Nothing earned yet (every plan KPI at 0) leaves the total empty, unless a measure counts in it (part 3: a
        // technician with no paid repair this month still has a total from T1 / T2 / T4…).
        $allZero = $scored !== [] && collect($scored)->every(fn (array $card): bool => (float) ($card['kpi']['fact'] ?? 0) === 0.0)
            && ! collect($measures)->contains(fn (array $measure): bool => (bool) ($measure['counts'] ?? false));
        $formula = null;

        if ($total !== null) {
            $parts = collect($entries)->map(fn (array $entry): ?array => $entry['kind'] === 'plan'
                ? ($entry['card']['mode'] === 'scored' ? [$entry['card']['kpi']['weight'] ?? null, $entry['card']['kpi']['score'] ?? 0] : null)
                : (($entry['measure']['counts'] ?? false) ? [$entry['measure']['weight'] ?? null, $entry['measure']['score'] ?? 0] : null))->filter();
            $formula = $parts->map(fn (array $part): string => KpiScreens::percent($part[0]).' × '.KpiScreens::decimal($part[1]))->implode(' + ')
                .' = '.KpiScreens::decimal($total);
        }

        $scoredCount = count($scored) + collect($measures)->filter(fn (array $measure): bool => (bool) ($measure['counts'] ?? false))->count();

        // S15a-2 part 3 (spec §13.1): technicians keep the "not yet" total card, with the month it starts, until T1 and
        // T2 are scored; a month without the technician measures (closed before part 3) keeps the first-version card.
        $techMeasures = collect($measures)->whereIn('code', ['repair_turnaround', 'first_time_fix']);
        $totalFrom = $isTech && $techMeasures->contains(fn (array $measure): bool => (bool) ($measure['info_only'] ?? false))
            ? $techMeasures->pluck('scored_from')->filter()->max()
            : null;
        $showTotal = match ($kind) {
            'sales' => true,
            'measures' => ! (count($infoMeasures) === count($measures) && $measures !== []),
            'tech' => ! $isSales && $techMeasures->isNotEmpty() && $totalFrom === null,
            default => false,
        };

        return [
            'kind' => $kind,
            'cards' => $cards,
            'total' => $total,
            'formula' => $formula,
            'total_state' => match (true) {
                $noPlan !== [] => 'no_plan',
                $total === null || $allZero => 'empty',
                default => 'ok',
            },
            'no_plan' => $noPlan,
            'entries' => $entries,
            'measures' => $measures,
            'control' => $control,
            'scored_count' => $scoredCount,
            // K43: every measure of the person is still information only (one notice instead of a badge per card).
            'all_info' => $measures !== [] && count($infoMeasures) === count($measures),
            'info_until' => $infoUntil,
            'weights' => $weights,
            // The total-score card is shown (else technicians get the "not yet" card, total_from = its first month).
            'show_total' => $showTotal,
            'total_from' => $totalFrom,
        ];
    }

    /**
     * The configured (unscaled) weights of the person's score role, by code: the card order and the "vazn N %" line
     * of an information-only measure.
     *
     * @param  list<string>  $roles
     * @return array<string, int|float>
     */
    public static function roleWeights(array $roles): array
    {
        $role = collect(config('crm.kpi.score_roles', []))->first(fn (string $role): bool => in_array($role, $roles, true));

        return $role !== null ? (array) config("crm.kpi.weights.{$role}", []) : [];
    }

    /**
     * The control figures shown in "Nazorat koʻrsatkichlari" (K37): the calculator's control map without the ones that
     * repeat a card (paid revenue, order count) or are only the parts of a rate.
     *
     * @param  array<string, mixed>  $control
     * @return array<string, mixed>
     */
    public static function controlFigures(array $control): array
    {
        return array_diff_key($control, array_flip(['paid_revenue', 'orders', 'amount_won', 'amount_all', 'below_offer_amount', 'amount_rate']));
    }

    /**
     * The line under a measure's percentage (design review major): for a share of money the two amounts first, then
     * the count ("21 700 000 / 155 000 000 soʻm · 3 / 11 ta"); for a count-based measure the count only. Older snapshots
     * without `basis` fall back to the configured one.
     *
     * @param  array<string, mixed>  $measure
     */
    public static function basisLine(array $measure): string
    {
        $count = (int) ($measure['count'] ?? 0);
        $counts = trans_choice('kpi_ui.measure.of', $count, ['hits' => (int) ($measure['hits'] ?? 0), 'count' => $count]);
        $basis = $measure['basis'] ?? config('crm.kpi.measures.'.($measure['code'] ?? '').'.basis', 'count');

        if ($basis !== 'amount') {
            return $counts;
        }

        return KpiScreens::whole($measure['numerator'] ?? 0).' / '.KpiScreens::whole($measure['denominator'] ?? 0).' '.__('crm.documents.currency').' · '.$counts;
    }

    /**
     * money / pct / count, by the control key's name.
     */
    public static function controlFormat(string $key): string
    {
        return match (true) {
            str_ends_with($key, '_rate') => 'pct',
            str_contains($key, 'revenue') || str_contains($key, 'amount') => 'money',
            default => 'count',
        };
    }
}
