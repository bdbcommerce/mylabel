<?php

namespace App\Livewire\Crm\Kpi;

use App\Enums\KpiCode;
use App\Livewire\Crm\Kpi\Concerns\ReplacesQueryParameter;
use App\Models\KpiMonth;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiAccess;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScreens;
use App\Services\Payments\PaymentAllocations;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /crm/kpi/plans (S15a spec screen 5, 8E, K12–K15): admin + finance read (else 403); only kpi.manage (admin) edits.
 * A quarter grid, company row first, then people by role and name. A month not started yet = inputs saved with one
 * Save (conflicts and a month that started meanwhile are refused per cell); a started month = the per-cell "change
 * with a reason" dialog, saved at once and logged; a closed month = read only. "Chorak…" and "copy last month" only
 * fill inputs after a preview. Phones: one month at a time.
 */
#[Layout('layouts::crm')]
class Plans extends Component
{
    use ReplacesQueryParameter;

    #[Url(as: 'quarter', history: true)]
    public string $quarter = '';

    /**
     * Editable (future-month) inputs: cell key => text.
     *
     * @var array<string, string>
     */
    public array $cells = [];

    /**
     * What each editable cell held when loaded (conflict check on Save).
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $original = [];

    /**
     * @var array<string, string>
     */
    public array $cellErrors = [];

    public string $notice = '';

    public function mount(): void
    {
        abort_unless(KpiAccess::seesAll(auth()->user()), 403);
        $requested = $this->quarter;
        $this->quarter = KpiScreens::normalizeQuarter($this->quarter);

        if ($requested !== '' && $requested !== $this->quarter) {
            $this->replaceQueryParameter('quarter', $this->quarter);
        }

        $this->loadCells();
    }

    public function updatedQuarter(): void
    {
        $this->quarter = KpiScreens::normalizeQuarter($this->quarter);
        $this->cellErrors = [];
        $this->notice = '';
        $this->loadCells();
    }

    public function previousQuarter(): void
    {
        $this->stepQuarter(1);
    }

    public function nextQuarter(): void
    {
        $this->stepQuarter(-1);
    }

    /**
     * One Save for every changed future cell (K15). Returns the number of cells with an error.
     */
    public function save(): int
    {
        $this->authorizeManage();
        $this->cellErrors = [];
        $this->notice = '';
        $saved = 0;
        $people = User::query()->whereKey(collect(array_keys($this->cells))->map(fn (string $key): ?int => self::parseKey($key)[0])->filter()->unique()->all())->get()->keyBy('id');

        foreach ($this->cells as $key => $text) {
            if (! array_key_exists($key, $this->original)) {
                continue;
            }

            [$userId, $code, $period] = self::parseKey($key);
            $value = PaymentAllocations::parseAmount($text);
            $before = PaymentAllocations::parseAmount($this->original[$key]);

            if ($value === $before) {
                continue;
            }

            if (($error = self::valueError($code, $value)) !== null) {
                $this->cellErrors[$key] = $error;

                continue;
            }

            if (KpiPlans::needsReason($period)) {
                $this->cellErrors[$key] = __('kpi_ui.plans.errors.started', ['month' => KpiScreens::monthName($period)]);

                continue;
            }

            $current = KpiPlan::query()->with('updater:id,name')->where('user_key', $userId ?? 0)->where('kpi_code', $code)->where('period', $period)->first();
            $currentValue = $current !== null ? (int) round((float) $current->target) : null;

            if ($currentValue !== $before) {
                $this->cellErrors[$key] = __('kpi_ui.plans.errors.conflict', ['name' => $current?->updater?->name ?? KpiPlanChange::query()->with('changer:id,name')->where('user_id', $userId)->where('kpi_code', $code)->where('period', $period)->latest('id')->first()?->changer?->name ?? '—']);

                continue;
            }

            try {
                app(KpiPlans::class)->set(auth()->user(), $userId !== null ? $people->get($userId) : null, $code, $period, $value);
                $this->original[$key] = $value === null ? '' : KpiScreens::whole($value);
                $this->cells[$key] = $this->original[$key];
                $saved++;
            } catch (TransitionNotAllowed $exception) {
                $this->cellErrors[$key] = $exception->getMessage();
            }
        }

        if ($saved > 0) {
            $this->notice = trans_choice('kpi_ui.plans.saved', $saved, ['n' => $saved]);
        }

        if ($this->cellErrors === []) {
            $this->dispatch('crm-guard-clean');
        }

        return count($this->cellErrors);
    }

    /**
     * Discard unsaved inputs.
     */
    public function resetCells(): void
    {
        $this->cellErrors = [];
        $this->notice = '';
        $this->loadCells();
        $this->dispatch('crm-guard-clean');
    }

    /**
     * K13: change (or enter, or remove) a started month's plan with a reason; saved at once and logged.
     */
    public function changePlan(string $key, string $value, string $reason): ?string
    {
        $this->authorizeManage();
        [$userId, $code, $period] = self::parseKey($key);

        if (! KpiPlans::needsReason($period) || KpiPeriods::isClosed($period)) {
            return __('kpi_ui.plans.errors.not_started');
        }

        $parsed = PaymentAllocations::parseAmount($value);

        if (($error = self::valueError($code, $parsed)) !== null) {
            return $error;
        }

        if (trim($reason) === '') {
            return __('kpi_ui.plans.errors.reason');
        }

        try {
            app(KpiPlans::class)->set(auth()->user(), $userId !== null ? User::query()->findOrFail($userId) : null, $code, $period, $parsed, $reason);
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        }

        $this->notice = __('kpi_ui.plans.changed');

        return null;
    }

    /**
     * "Chorak…" (K14): fill the row's not-started months with the same amount, or the quarter total split equally
     * (remainder to the last month). Only fills inputs; nothing is stored until Save.
     */
    public function fillQuarter(string $row, string $mode, string $amount): ?string
    {
        $this->authorizeManage();
        [$userId, $code] = self::parseKey($row.'__'.str_replace('-', '', KpiPeriods::current()));
        $value = PaymentAllocations::parseAmount($amount);

        if ($value === null || ($error = self::valueError($code, $value)) !== null) {
            return $error ?? __('kpi_ui.plans.errors.zero');
        }

        $keys = array_values(array_filter(array_map(fn (string $period): string => self::key($userId, $code, $period), KpiScreens::quarterMonths($this->quarter)),
            fn (string $key): bool => array_key_exists($key, $this->original)));

        if ($keys === []) {
            return __('kpi_ui.plans.errors.nothing_to_fill');
        }

        $parts = $mode === 'split' ? self::split($value, count($keys)) : array_fill(0, count($keys), $value);

        if ($mode === 'split' && in_array(0, $parts, true)) {
            return __('kpi_ui.plans.errors.split_small');
        }

        foreach ($keys as $index => $key) {
            $this->cells[$key] = KpiScreens::whole($parts[$index]);
            unset($this->cellErrors[$key]);
        }

        $this->dispatch('crm-guard-dirty');

        return null;
    }

    /**
     * The copy dialog's choices with their preview counts (K14): only months not started yet, each from the month before.
     *
     * @return list<array{value: string, label: string, fill: int, keep: int, skip: int, overwrite: int}>
     */
    public function copyChoices(): array
    {
        $this->authorizeManage();
        $choices = [];

        foreach (KpiScreens::quarterMonths($this->quarter) as $period) {
            if (KpiPlans::needsReason($period)) {
                continue;
            }

            $plan = $this->copyPlan($period, false);
            $choices[] = [
                'value' => $period,
                'label' => __('kpi_ui.plans.copy_option', ['to' => KpiScreens::monthLabel($period), 'from' => KpiScreens::monthLabel(KpiPeriods::previous($period))]),
                'fill' => count($plan['fill']),
                'keep' => $plan['keep'],
                'skip' => $plan['skip'],
                'overwrite' => count($this->copyPlan($period, true)['fill']),
            ];
        }

        return $choices;
    }

    public function copyPrevious(string $period, bool $overwrite = false): ?string
    {
        $this->authorizeManage();

        if (! in_array($period, KpiScreens::quarterMonths($this->quarter), true) || KpiPlans::needsReason($period)) {
            return __('kpi_ui.plans.errors.not_started_only');
        }

        $plan = $this->copyPlan($period, $overwrite);

        foreach ($plan['fill'] as $key => $value) {
            $this->cells[$key] = KpiScreens::whole($value);
            unset($this->cellErrors[$key]);
        }

        $this->notice = trans_choice('kpi_ui.plans.copied', count($plan['fill']), ['n' => count($plan['fill'])]);
        $this->dispatch('crm-guard-dirty');

        return null;
    }

    public function render(): View
    {
        abort_unless(KpiAccess::seesAll(auth()->user()), 403);
        $months = KpiScreens::quarterMonths($this->quarter);
        $rows = $this->rows($months);
        $plans = KpiPlan::query()->whereIn('period', $months)->get();
        $planOf = fn (?int $userId, string $code, string $period): ?float => ($plan = $plans->first(fn (KpiPlan $plan): bool => $plan->user_id === $userId && $plan->kpi_code->value === $code && $plan->period === $period)) !== null ? (float) $plan->target : null;
        $changes = KpiPlanChange::query()->with(['changer:id,name', 'user:id,name'])->whereIn('period', $months)->where('after_start', true)->latest('id')->get();

        return view('livewire.crm.kpi.plans', [
            'months' => $months,
            'monthStates' => collect($months)->mapWithKeys(fn (string $period): array => [$period => match (true) {
                KpiPeriods::isClosed($period) => 'closed',
                KpiPlans::needsReason($period) => 'started',
                default => 'future',
            }])->all(),
            'rows' => $rows,
            'planOf' => $planOf,
            'personalSums' => collect($months)->mapWithKeys(fn (string $period): array => [$period => (float) $plans->where('period', $period)->whereNotNull('user_id')
                ->filter(fn (KpiPlan $plan): bool => in_array($plan->kpi_code, [KpiCode::SalesRevenue, KpiCode::ServiceRevenue], true))->sum('target')])->all(),
            'changes' => $changes,
            'changedCells' => $changes->map(fn (KpiPlanChange $change): string => self::key($change->user_id, $change->kpi_code->value, $change->period))->unique()->all(),
            'canManage' => auth()->user()->can('manage', KpiPlan::class),
            'quarterOptions' => collect(KpiScreens::quarters())->mapWithKeys(fn (string $quarter): array => [$quarter => KpiScreens::quarterLabel($quarter)])->all(),
            'dirtyCount' => collect($this->cells)->filter(fn (string $text, string $key): bool => array_key_exists($key, $this->original) && PaymentAllocations::parseAmount($text) !== PaymentAllocations::parseAmount($this->original[$key]))->count(),
        ])->title(__('kpi_ui.sections.plans'));
    }

    public static function key(?int $userId, KpiCode|string $code, string $period): string
    {
        $code = $code instanceof KpiCode ? $code->value : $code;

        return ($userId ?? 0).'__'.$code.'__'.str_replace('-', '', $period);
    }

    /**
     * @return array{0: ?int, 1: KpiCode, 2: string}
     */
    public static function parseKey(string $key): array
    {
        $parts = explode('__', $key);
        $parts[2] = isset($parts[2]) && strlen($parts[2]) === 6 ? substr($parts[2], 0, 4).'-'.substr($parts[2], 4) : '';
        abort_unless(count($parts) === 3 && ctype_digit($parts[0]) && KpiCode::tryFrom($parts[1]) !== null && KpiPeriods::isValid($parts[2]), 404);

        return [(int) $parts[0] === 0 ? null : (int) $parts[0], KpiCode::from($parts[1]), $parts[2]];
    }

    /**
     * K15: empty = no plan; whole numbers only (spaces allowed); 0 refused; a count 1–999.
     */
    public static function valueError(KpiCode $code, int|false|null $value): ?string
    {
        return match (true) {
            $value === false => __($code->isCount() ? 'kpi_ui.plans.errors.count' : 'kpi_ui.plans.errors.whole'),
            $value === 0 => __('kpi_ui.plans.errors.zero'),
            $value !== null && $code->isCount() && $value > 999 => __('kpi_ui.plans.errors.count'),
            default => null,
        };
    }

    /**
     * Total split equally, the remainder on the last part.
     *
     * @return list<int>
     */
    public static function split(int $total, int $parts): array
    {
        $each = intdiv($total, $parts);
        $result = array_fill(0, $parts, $each);
        $result[$parts - 1] += $total - $each * $parts;

        return $result;
    }

    /**
     * Grid rows: the company row, then sales managers, technical service, then anyone else holding a plan in the
     * quarter; by name inside each group.
     *
     * @param  list<string>  $months
     * @return list<array{group: string, user_id: ?int, name: string, codes: list<string>}>
     */
    private function rows(array $months): array
    {
        $rows = [['group' => 'company', 'user_id' => null, 'name' => __('kpi_ui.plans.company'), 'codes' => [KpiCode::CompanyRevenue->value]]];
        $planned = KpiPlan::query()->whereIn('period', $months)->whereNotNull('user_id')->get()->groupBy('user_id');
        $users = User::query()->with('roles:id,name')
            ->where(fn ($query) => $query->whereHas('roles', fn ($roles) => $roles->whereIn('name', ['sales-manager', 'technical-service', 'delivery']))->orWhereKey($planned->keys()->all()))
            ->orderBy('name')->get();
        $groups = ['sales' => [], 'tech' => [], 'courier' => [], 'other' => []];

        foreach ($users as $user) {
            $roles = $user->roles->pluck('name')->all();
            $codes = collect(in_array('sales-manager', $roles, true) ? [KpiCode::SalesRevenue->value, KpiCode::NewPayingClients->value] : [])
                ->merge(in_array('technical-service', $roles, true) ? [KpiCode::ServiceRevenue->value] : [])
                // S15a-2 part 2: D2, a courier's completed deliveries against a plan count.
                ->merge(in_array('delivery', $roles, true) ? [KpiCode::CompletedDeliveries->value] : [])
                ->merge($planned->get($user->id, collect())->map(fn (KpiPlan $plan): string => $plan->kpi_code->value))
                ->unique()->sortBy(fn (string $code): int => (int) array_search(KpiCode::from($code), KpiCode::cases(), true))->values()->all();
            $group = in_array('sales-manager', $roles, true) ? 'sales' : (in_array('technical-service', $roles, true) ? 'tech' : (in_array('delivery', $roles, true) ? 'courier' : 'other'));
            $groups[$group][] = ['group' => $group, 'user_id' => $user->id, 'name' => $user->name, 'codes' => $codes];
        }

        return array_merge($rows, $groups['sales'], $groups['tech'], $groups['courier'], $groups['other']);
    }

    private function loadCells(): void
    {
        $months = KpiScreens::quarterMonths($this->quarter);
        $plans = KpiPlan::query()->whereIn('period', $months)->get();
        // QA: decided once per request, never per cell.
        $editable = self::editableMonths($months);
        $this->cells = [];
        $this->original = [];

        foreach ($this->rows($months) as $row) {
            foreach ($row['codes'] as $code) {
                foreach ($months as $period) {
                    if (! in_array($period, $editable, true)) {
                        continue;
                    }

                    $plan = $plans->first(fn (KpiPlan $plan): bool => $plan->user_id === $row['user_id'] && $plan->kpi_code->value === $code && $plan->period === $period);
                    $key = self::key($row['user_id'], $code, $period);
                    $this->cells[$key] = $plan !== null ? KpiScreens::whole($plan->target) : '';
                    $this->original[$key] = $this->cells[$key];
                }
            }
        }
    }

    /**
     * The months of the list that are neither started nor closed (one query).
     *
     * @param  list<string>  $months
     * @return list<string>
     */
    public static function editableMonths(array $months): array
    {
        $closed = KpiMonth::query()->whereIn('period', $months)->whereNotNull('closed_at')->pluck('period')->all();

        return array_values(array_filter($months, fn (string $period): bool => ! KpiPlans::needsReason($period)
            && ! in_array($period, $closed, true) && ! KpiPeriods::isBeforeStart($period)));
    }

    /**
     * @return array{fill: array<string, int>, keep: int, skip: int}
     */
    private function copyPlan(string $period, bool $overwrite): array
    {
        $previous = KpiPeriods::previous($period);
        $source = KpiPlan::query()->where('period', $previous)->get();
        $result = ['fill' => [], 'keep' => 0, 'skip' => 0];

        foreach ($this->rows(KpiScreens::quarterMonths($this->quarter)) as $row) {
            foreach ($row['codes'] as $code) {
                $key = self::key($row['user_id'], $code, $period);

                if (! array_key_exists($key, $this->original)) {
                    continue;
                }

                $previousKey = self::key($row['user_id'], $code, $previous);
                $value = array_key_exists($previousKey, $this->cells)
                    ? PaymentAllocations::parseAmount($this->cells[$previousKey])
                    : (($plan = $source->first(fn (KpiPlan $plan): bool => $plan->user_id === $row['user_id'] && $plan->kpi_code->value === $code)) !== null ? (int) round((float) $plan->target) : null);

                if (! is_int($value) || $value <= 0) {
                    $result['skip']++;

                    continue;
                }

                if (trim($this->cells[$key] ?? '') !== '' && ! $overwrite) {
                    $result['keep']++;

                    continue;
                }

                $result['fill'][$key] = $value;
            }
        }

        return $result;
    }

    private function stepQuarter(int $step): void
    {
        $quarters = KpiScreens::quarters();
        $position = array_search($this->quarter, $quarters, true);

        if ($position !== false && isset($quarters[$position + $step])) {
            $this->quarter = $quarters[$position + $step];
            $this->updatedQuarter();
        }
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()->can('manage', KpiPlan::class), 403);
    }
}
