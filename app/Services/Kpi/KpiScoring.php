<?php

namespace App\Services\Kpi;

use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Models\KpiEntry;
use App\Models\KpiMonth;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * KPI figures per person and month (S15a U8, addendum §10.1, pm notes 2026-12-02):
 *  - fact: sales / service revenue = Σ counted ledger rows of the month (opening rows never); new paying clients =
 *    companies whose first sales plus (of a streak not fully taken back) lands in the month for that manager;
 *  - achievement = fact ÷ plan; score = achievement capped at crm.kpi.cap_pct, 0 below crm.kpi.threshold_pct; no plan
 *    = no score;
 *  - total score only for crm.kpi.score_roles (sales managers), weights scaled over the KPIs scored that month;
 *    technical service gets fact / plan / achievement for service revenue, no total; the company row (admin) is
 *    information only (U7).
 * A closed month is read from its frozen snapshot.
 */
class KpiScoring
{
    /**
     * Default KPI codes shown per role (others appear when the person has a fact or a plan).
     *
     * @var array<string, list<KpiCode>>
     */
    private const ROLE_CODES = [
        'sales-manager' => [KpiCode::SalesRevenue, KpiCode::NewPayingClients],
        'technical-service' => [KpiCode::ServiceRevenue],
    ];

    /**
     * fact ÷ plan in percent, unrounded (the 70 % threshold and the cap use the exact value; rounding to one decimal is
     * display only, spec §3); null without a positive plan.
     */
    public static function achievement(float $fact, ?float $plan): ?float
    {
        if ($plan === null || $plan <= 0) {
            return null;
        }

        return $fact * 100 / $plan;
    }

    /**
     * U8: 0 below the threshold, capped at the cap; null without an achievement.
     */
    public static function score(?float $achievement): ?float
    {
        if ($achievement === null) {
            return null;
        }

        if ($achievement < (float) config('crm.kpi.threshold_pct', 70)) {
            return 0.0;
        }

        return min($achievement, (float) config('crm.kpi.cap_pct', 150));
    }

    /**
     * The month's figures: the frozen snapshot of a closed month, else computed now.
     *
     * @return array<string, mixed>
     */
    public function report(string $period): array
    {
        $month = KpiMonth::query()->where('period', $period)->first();

        if ($month !== null && $month->isClosed() && is_array($month->snapshot)) {
            return $month->snapshot;
        }

        return $this->compute($period);
    }

    /**
     * What $viewer may read of the month (U6): everything for admin + finance; otherwise only their own person row,
     * no company figures. Nothing without kpi.view.
     *
     * @return array<string, mixed>
     */
    public function reportFor(User $viewer, string $period): array
    {
        if (! $viewer->can('kpi.view')) {
            return ['period' => $period, 'closed' => false, 'people' => [], 'company' => null];
        }

        $report = $this->report($period);

        if (KpiAccess::seesAll($viewer)) {
            return $report;
        }

        return [
            'period' => $report['period'],
            'closed' => $report['closed'],
            'people' => array_values(array_filter($report['people'], fn (array $person): bool => $person['user_id'] === $viewer->id)),
            'company' => null,
        ];
    }

    /**
     * Live figures of a month (used for open months and to build the snapshot at close).
     *
     * @return array{period: string, closed: bool, people: list<array<string, mixed>>, company: array<string, mixed>}
     */
    public function compute(string $period): array
    {
        $sums = KpiEntry::query()->counted()->where('period', $period)
            ->selectRaw('kpi_code, user_id, sum(amount) as total, count(*) as row_count')
            ->groupBy('kpi_code', 'user_id')->get();
        $facts = [];
        $rows = [];

        foreach ($sums as $sum) {
            $code = $sum->kpi_code instanceof KpiCode ? $sum->kpi_code->value : (string) $sum->kpi_code;
            $key = $sum->user_id === null ? 0 : (int) $sum->user_id;
            $facts[$key][$code] = (float) $sum->total;
            $rows[$key][$code] = (int) $sum->row_count;
        }

        $newClients = $this->newPayingClients($period);
        $plans = KpiPlan::query()->where('period', $period)->get();
        $planOf = fn (?int $userId, KpiCode $code): ?float => ($plan = $plans->first(fn (KpiPlan $plan): bool => $plan->user_id === $userId && $plan->kpi_code === $code)) !== null ? (float) $plan->target : null;

        $userIds = collect(array_keys($facts))->reject(fn (int $id): bool => $id === 0)
            ->merge(array_keys($newClients))
            ->merge($plans->pluck('user_id')->filter())
            ->merge(User::query()->whereHas('roles', fn ($roles) => $roles->whereIn('name', array_keys(self::ROLE_CODES)))->pluck('id'))
            ->unique()->values();
        $users = User::query()->with('roles:id,name')->whereKey($userIds)->orderBy('name')->get();

        // Plan changes made after the month started (old → new, when, reason): shown to the person on their card.
        $planChanges = KpiPlanChange::query()->where('period', $period)->where('after_start', true)->orderBy('id')->get()
            ->groupBy(fn (KpiPlanChange $change): string => ($change->user_id ?? 0).'|'.$change->kpi_code->value)
            ->map(fn (Collection $changes): Collection => $changes->map(fn (KpiPlanChange $change): array => [
                'old' => $change->old_target !== null ? (float) $change->old_target : null,
                'new' => $change->new_target !== null ? (float) $change->new_target : null,
                'at' => $change->created_at?->toIso8601String(),
                'reason' => $change->reason,
            ]));

        $people = $users->map(function (User $user) use ($facts, $rows, $newClients, $planOf, $planChanges): array {
            $roles = $user->roles->pluck('name')->values()->all();
            $codes = $this->codesFor($roles, $facts[$user->id] ?? [], $newClients[$user->id] ?? [], $planOf, $user->id);
            $kpis = [];
            $scoreRole = collect(config('crm.kpi.score_roles', []))->first(fn (string $role): bool => in_array($role, $roles, true));
            $weighted = $scoreRole !== null ? (array) config("crm.kpi.weights.{$scoreRole}", []) : [];

            foreach ($codes as $code) {
                $fact = $code === KpiCode::NewPayingClients
                    ? (float) count($newClients[$user->id] ?? [])
                    : (float) ($facts[$user->id][$code->value] ?? 0);
                $plan = $planOf($user->id, $code);
                $achievement = self::achievement($fact, $plan);
                // scored = has a score and counts in the total (sales managers); plain = fact / plan / achievement only
                // (technical service until Part C2, an operator or admin who is an order's manager).
                $scored = array_key_exists($code->value, $weighted);

                $kpis[$code->value] = [
                    'fact' => $fact,
                    'plan' => $plan,
                    'achievement' => $achievement,
                    'score' => $scored ? self::score($achievement) : null,
                    'mode' => $scored ? 'scored' : 'plain',
                    'rows' => $code === KpiCode::NewPayingClients ? count($newClients[$user->id] ?? []) : ($rows[$user->id][$code->value] ?? 0),
                ];
            }

            [$total, $weights] = $this->total($weighted, $kpis);

            foreach ($kpis as $code => $kpi) {
                $kpis[$code]['weight'] = $weights[$code] ?? null;
                $kpis[$code]['plan_changes'] = $planChanges->get($user->id.'|'.$code, collect())->values()->all();
            }

            return [
                'user_id' => $user->id,
                'name' => $user->name,
                'roles' => $roles,
                'kpis' => $kpis,
                'total' => $total,
                'new_client_ids' => $newClients[$user->id] ?? [],
            ];
        })->values()->all();

        $companyFact = (float) collect($facts)->flatten()->sum();
        $companyPlan = $planOf(null, KpiCode::CompanyRevenue);

        return [
            'period' => $period,
            'closed' => false,
            'people' => $people,
            'company' => [
                'fact' => $companyFact,
                'sales' => (float) collect($facts)->sum(fn (array $codes): float => (float) ($codes[KpiCode::SalesRevenue->value] ?? 0)),
                'service' => (float) collect($facts)->sum(fn (array $codes): float => (float) ($codes[KpiCode::ServiceRevenue->value] ?? 0)),
                'unassigned' => (float) collect($facts[0] ?? [])->sum(),
                // The company split (spec screen 4): unassigned sales / service rows, so assigned = code total − these.
                'unassigned_sales' => (float) ($facts[0][KpiCode::SalesRevenue->value] ?? 0),
                'unassigned_service' => (float) ($facts[0][KpiCode::ServiceRevenue->value] ?? 0),
                'plan' => $companyPlan,
                'achievement' => self::achievement($companyFact, $companyPlan),
                'mode' => 'info',
                'plan_changes' => $planChanges->get('0|'.KpiCode::CompanyRevenue->value, collect())->values()->all(),
                'rows' => (int) collect($rows)->flatten()->sum(),
            ],
        ];
    }

    /**
     * S3 (spec §10 A5): the companies whose first-ever counted sales row (flag new_client) is a fully_paid row of this
     * month credited to a person, while that streak is still counted (net > 0). A streak back at 0 stops counting in
     * its month; a closed month keeps its frozen count; a later re-payment never makes the client new again.
     *
     * @return array<int, list<int>> user id => company ids
     */
    public function newPayingClients(string $period): array
    {
        $firsts = KpiEntry::query()->where('kpi_code', KpiCode::SalesRevenue)->where('period', $period)
            ->where('kind', KpiEntryKind::FullyPaid)->where('new_client', true)
            ->whereNotNull('user_id')->whereNotNull('company_id')
            ->get(['id', 'kpi_source_id', 'streak', 'company_id', 'user_id']);
        $result = [];

        foreach ($firsts as $first) {
            $net = (float) KpiEntry::query()->where('kpi_source_id', $first->kpi_source_id)->where('streak', $first->streak)->sum('amount');

            if ($net > 0) {
                $result[(int) $first->user_id][] = (int) $first->company_id;
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $roles
     * @param  array<string, float>  $facts
     * @param  list<int>  $newClients
     * @param  callable(?int, KpiCode): ?float  $planOf
     * @return list<KpiCode>
     */
    private function codesFor(array $roles, array $facts, array $newClients, callable $planOf, int $userId): array
    {
        $codes = collect($roles)->flatMap(fn (string $role): array => self::ROLE_CODES[$role] ?? []);

        foreach ([KpiCode::SalesRevenue, KpiCode::NewPayingClients, KpiCode::ServiceRevenue] as $code) {
            $hasFact = $code === KpiCode::NewPayingClients ? $newClients !== [] : (float) ($facts[$code->value] ?? 0) !== 0.0;

            if ($hasFact || $planOf($userId, $code) !== null) {
                $codes->push($code);
            }
        }

        return $codes->unique(fn (KpiCode $code): string => $code->value)
            ->sortBy(fn (KpiCode $code): int => array_search($code, KpiCode::cases(), true))->values()->all();
    }

    /**
     * Total score for a score role (Q1, U4): the role's weights over the KPIs that exist in this version, scaled to
     * 100 % (information-only ones excluded); every one of them must have a score (a plan), else there is no total.
     * Unrounded: rounding is display only.
     *
     * @param  array<string, int|float>  $weighted  the score role's weights by KPI code (empty = not a score role)
     * @param  array<string, array<string, mixed>>  $kpis
     * @return array{0: ?float, 1: array<string, float>}
     */
    private function total(array $weighted, array $kpis): array
    {
        $weights = collect($weighted)->filter(fn (int|float $weight, string $code): bool => array_key_exists($code, $kpis) && $weight > 0);

        if ($weights->isEmpty()) {
            return [null, []];
        }

        $sum = (float) $weights->sum();
        $scaled = $weights->map(fn (int|float $weight): float => $weight * 100 / $sum)->all();

        if ($weights->keys()->contains(fn (string $code): bool => $kpis[$code]['score'] === null)) {
            return [null, $scaled];
        }

        return [$weights->sum(fn (int|float $weight, string $code): float => $weight / $sum * (float) $kpis[$code]['score']), $scaled];
    }
}
