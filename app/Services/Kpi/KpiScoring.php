<?php

namespace App\Services\Kpi;

use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\KpiMeasure;
use App\Models\KpiEntry;
use App\Models\KpiMonth;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\User;
use App\Services\Kpi\Measures\CourierDeliveries;
use Illuminate\Support\Collection;

/**
 * KPI figures per person and month (S15a U8, addendum §10.1, pm notes 2026-12-02):
 *  - fact: sales / service revenue = Σ counted ledger rows of the month (opening rows never); new paying clients =
 *    companies whose first sales plus (of a streak not fully taken back) lands in the month for that manager;
 *  - achievement = fact ÷ plan; score = achievement capped at crm.kpi.cap_pct, 0 below crm.kpi.threshold_pct; no plan
 *    = no score;
 *  - total score only for crm.kpi.score_roles, weights scaled over the KPIs scored that month; technical service gets a
 *    total only from the month T1 and T2 are scored (S15a-2 part 3), until then fact / plan / achievement for service
 *    revenue; the company row (admin) is information only (U7).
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
        'delivery' => [KpiCode::CompletedDeliveries],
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
        // D2 (S15a-2 part 2): a courier's completed deliveries, a plan KPI computed from deliveries (never in the
        // company revenue figures).
        $deliveryCounts = app(CourierDeliveries::class)->forPeriod($period)->countBy('assigned_user_id')->all();
        foreach ($deliveryCounts as $courierId => $deliveryCount) {
            $facts[(int) $courierId][KpiCode::CompletedDeliveries->value] = (float) $deliveryCount;
            $rows[(int) $courierId][KpiCode::CompletedDeliveries->value] = (int) $deliveryCount;
        }
        $plans = KpiPlan::query()->where('period', $period)->get();
        $planOf = fn (?int $userId, KpiCode $code): ?float => ($plan = $plans->first(fn (KpiPlan $plan): bool => $plan->user_id === $userId && $plan->kpi_code === $code)) !== null ? (float) $plan->target : null;

        $userIds = collect(array_keys($facts))->reject(fn (int $id): bool => $id === 0)
            ->merge(array_keys($newClients))
            ->merge($plans->pluck('user_id')->filter())
            ->merge(User::query()->whereHas('roles', fn ($roles) => $roles->whereIn('name', [...array_keys(self::ROLE_CODES), ...KpiMeasures::measureRoles()]))->pluck('id'))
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

        // S15a-2: the computed measures (reports, never ledger rows), per measure and credited user.
        $measureRows = app(KpiMeasures::class)->compute($period);

        $people = $users->map(function (User $user) use ($facts, $rows, $newClients, $planOf, $planChanges, $measureRows, $period): array {
            $roles = $user->roles->pluck('name')->values()->all();
            $codes = $this->codesFor($roles, $facts[$user->id] ?? [], $newClients[$user->id] ?? [], $planOf, $user->id);
            $kpis = [];
            $scoreRole = collect(config('crm.kpi.score_roles', []))->first(fn (string $role): bool => in_array($role, $roles, true));
            $weighted = $scoreRole !== null ? (array) config("crm.kpi.weights.{$scoreRole}", []) : [];

            // S15a-2 part 3 (pm default 4): technicians are scored only once T1 and T2 have left their information
            // period; until then T3 stays fact / plan / achievement (no score, no weight, no total), as in the first version.
            if ($scoreRole === 'technical-service' && (KpiMeasures::isInfoOnly(KpiMeasure::RepairTurnaround, $period) || KpiMeasures::isInfoOnly(KpiMeasure::FirstTimeFix, $period))) {
                $weighted = [];
            }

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

            $measures = [];

            foreach (KpiMeasures::forRoles($roles) as $measure) {
                $measures[$measure->value] = KpiMeasures::result($measure, $period, $measureRows[$measure->value][$user->id] ?? null);
            }

            [$total, $weights] = $this->total($weighted, $kpis, $measures);

            // S15a-2 part 2 (QA item 6): operator / finance / courier totals start only when the role's measures have left
            // their information period; until then D2's fact / plan / achievement still show, without a total.
            if (in_array($scoreRole, ['technical-service', 'operator', 'finance', 'delivery', 'purchase-manager'], true)
                && collect($measures)->contains(fn (array $measure): bool => (bool) $measure['info_only'])) {
                $total = null;
                // QA retest: no total, so no weight on D2's card either.
                $weights = [];
            }

            foreach ($measures as $code => $measure) {
                $measures[$code]['weight'] = $weights[$code] ?? null;
            }

            foreach ($kpis as $code => $kpi) {
                $kpis[$code]['weight'] = $weights[$code] ?? null;
                $kpis[$code]['plan_changes'] = $planChanges->get($user->id.'|'.$code, collect())->values()->all();
            }

            return [
                'user_id' => $user->id,
                'name' => $user->name,
                'roles' => $roles,
                'kpis' => $kpis,
                'measures' => $measures,
                'total' => $total,
                'new_client_ids' => $newClients[$user->id] ?? [],
            ];
        })->values()->all();

        // Money of the ledger codes only (D2 delivery counts live in the same map).
        $ledger = array_flip(array_map(fn (KpiCode $code): string => $code->value, KpiCode::ledgerCodes()));
        $companyFact = (float) collect($facts)->sum(fn (array $codes): float => (float) array_sum(array_intersect_key($codes, $ledger)));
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
                'rows' => (int) collect($rows)->sum(fn (array $codes): int => (int) array_sum(array_intersect_key($codes, $ledger))),
            ],
        ];
    }

    /**
     * S3 (kpi-analyst note 2026-12-03): the flag sits on a company's first-ever counted sales row (KpiEvaluator); the
     * count belongs to that row's source (the company's first order), not to its streak. The company counts once while
     * that order has counted money: in the flagged row's month, or, when that month was closed without it (fully
     * reversed before the close), in the month of the re-payment row (the first plus of the order's current streak).
     * Credited to the flagged row's person; never for another order or another manager; closed months never change.
     *
     * @return array<int, list<int>> user id => company ids
     */
    public function newPayingClients(string $period): array
    {
        $flagged = fn () => KpiEntry::query()->where('kpi_code', KpiCode::SalesRevenue)
            ->where('kind', KpiEntryKind::FullyPaid)->where('new_client', true)
            ->whereNotNull('user_id')->whereNotNull('company_id')->whereNotNull('period');
        $repaidHere = KpiEntry::query()->where('kpi_code', KpiCode::SalesRevenue)->where('period', $period)
            ->where('kind', KpiEntryKind::FullyPaid)->select('kpi_source_id');
        $firsts = $flagged()->where(fn ($query) => $query->where('period', $period)
            ->orWhere(fn ($query) => $query->where('period', '<', $period)->whereIn('kpi_source_id', $repaidHere)))
            ->get(['id', 'kpi_source_id', 'streak', 'company_id', 'user_id', 'period']);
        $result = [];
        // One query for every candidate source's rows (the Team page must not grow by a query per person).
        $bySource = KpiEntry::query()->whereIn('kpi_source_id', $firsts->pluck('kpi_source_id')->unique()->all())->orderBy('id')
            ->get(['id', 'kpi_source_id', 'streak', 'amount', 'kind', 'period'])->groupBy('kpi_source_id');
        $closed = [];

        foreach ($firsts as $first) {
            $rows = $bySource->get($first->kpi_source_id, collect());

            if ((float) $rows->sum('amount') <= 0) {
                continue;
            }

            $month = $first->period;

            if ($month !== $period) {
                // Moves only when the flagged month was closed without the company (reversed before that close).
                $closed[$month] ??= KpiPeriods::isClosed($month);

                if (! $closed[$month] || $this->countedInClosedMonth($month, (int) $first->user_id, (int) $first->company_id)) {
                    continue;
                }

                $repayment = $rows->where('streak', $rows->max('streak'))->first(fn (KpiEntry $row): bool => (float) $row->amount > 0);
                $month = $repayment?->period;
            }

            if ($month === $period) {
                $result[(int) $first->user_id][] = (int) $first->company_id;
            }
        }

        return array_map(fn (array $ids): array => array_values(array_unique($ids)), $result);
    }

    /**
     * @var array<string, mixed>
     */
    private array $snapshots = [];

    private function countedInClosedMonth(string $period, int $userId, int $companyId): bool
    {
        $snapshot = $this->snapshots[$period] ??= KpiMonth::query()->where('period', $period)->value('snapshot');
        $snapshot = is_string($snapshot) ? json_decode($snapshot, true) : $snapshot;
        $person = collect($snapshot['people'] ?? [])->firstWhere('user_id', $userId);

        return in_array($companyId, $person['new_client_ids'] ?? [], true);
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

        foreach ([KpiCode::SalesRevenue, KpiCode::NewPayingClients, KpiCode::ServiceRevenue, KpiCode::CompletedDeliveries] as $code) {
            $hasFact = $code === KpiCode::NewPayingClients ? $newClients !== [] : (float) ($facts[$code->value] ?? 0) !== 0.0;

            if ($hasFact || $planOf($userId, $code) !== null) {
                $codes->push($code);
            }
        }

        return $codes->unique(fn (KpiCode $code): string => $code->value)
            ->sortBy(fn (KpiCode $code): int => array_search($code, KpiCode::cases(), true))->values()->all();
    }

    /**
     * Total score for a score role (Q1, U4, S15a-2): the role's weights over the plan KPIs that exist and the measures
     * that count this month (scored, not information-only, with items), scaled to 100 %. A plan KPI without a plan has
     * no score and cancels the total (Q1); a measure that doesn't count is left out and its weight spread over the
     * others (designer default 1, 2026-12-03). Unrounded: rounding is display only.
     *
     * @param  array<string, int|float>  $weighted  the score role's weights by code (empty = not a score role)
     * @param  array<string, array<string, mixed>>  $kpis
     * @param  array<string, array<string, mixed>>  $measures
     * @return array{0: ?float, 1: array<string, float>}
     */
    private function total(array $weighted, array $kpis, array $measures = []): array
    {
        $weights = collect($weighted)->filter(fn (int|float $weight, string $code): bool => $weight > 0
            && (array_key_exists($code, $kpis) || (($measures[$code]['counts'] ?? false) === true)));

        if ($weights->isEmpty()) {
            return [null, []];
        }

        $sum = (float) $weights->sum();
        $scaled = $weights->map(fn (int|float $weight): float => $weight * 100 / $sum)->all();
        $score = fn (string $code): ?float => $kpis[$code]['score'] ?? $measures[$code]['score'] ?? null;

        if ($weights->keys()->contains(fn (string $code): bool => $score($code) === null)) {
            return [null, $scaled];
        }

        return [$weights->sum(fn (int|float $weight, string $code): float => $weight / $sum * (float) $score($code)), $scaled];
    }
}
