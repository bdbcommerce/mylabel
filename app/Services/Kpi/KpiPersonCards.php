<?php

namespace App\Services\Kpi;

use App\Enums\KpiCode;

/**
 * What the KPI cards show for one person (S15a spec §3, §4.1, K16, review §4.1): sales manager = scored cards + total;
 * technician = plain service card (plan, achievement, no score) + a "not yet" total card; anyone else with a fact =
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
            $cards !== [] => 'fact',
            default => 'none',
        };

        $scored = array_values(array_filter($cards, fn (array $card): bool => $card['mode'] === 'scored'));
        $total = isset($row['total']) ? (float) $row['total'] : null;
        $noPlan = array_values(array_map(fn (array $card): string => $card['code'], array_filter($scored, fn (array $card): bool => ($card['kpi']['plan'] ?? null) === null)));
        $allZero = $scored !== [] && collect($scored)->every(fn (array $card): bool => (float) ($card['kpi']['fact'] ?? 0) === 0.0);
        $formula = null;

        if ($total !== null) {
            $formula = collect($scored)->map(fn (array $card): string => KpiScreens::percent($card['kpi']['weight'] ?? null).' × '
                .KpiScreens::decimal($card['kpi']['score'] ?? 0))->implode(' + ').' = '.KpiScreens::decimal($total);
        }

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
        ];
    }
}
