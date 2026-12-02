<?php

namespace App\Services\Kpi;

use App\Enums\KpiCode;
use App\Models\KpiMonth;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\PaymentAllocations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * KPI plans (S15a review §6): only kpi.manage (admin) writes them. Free until the month starts; from its first day a
 * reason is required; never for a closed month (or one before the KPI start month). Every set / change / removal is
 * logged in kpi_plan_changes (old → new, who, when, reason). The company row (no person) holds only company revenue;
 * every other code is per staff member. Targets are whole numbers (UZS, or a count), spaces allowed.
 */
class KpiPlans
{
    /**
     * Set, change or (target null / empty) remove one plan. Returns the plan, or null when removed / unchanged-empty.
     *
     * @throws TransitionNotAllowed
     */
    public function set(User $actor, ?User $person, KpiCode $code, string $period, int|float|string|null $target, ?string $reason = null): ?KpiPlan
    {
        Gate::forUser($actor)->authorize('manage', KpiPlan::class);
        $this->checkPeriod($period);

        if ($code->isCompanyWide() !== ($person === null)) {
            throw new TransitionNotAllowed(__($person === null ? 'kpi.errors.plan_needs_person' : 'kpi.errors.plan_company_only'));
        }

        if ($person !== null && ! $person->can('crm.access')) {
            throw new TransitionNotAllowed(__('kpi.errors.plan_not_staff'));
        }

        $value = PaymentAllocations::parseAmount($target);

        // Spec K15: empty = no plan; 0 is refused; a count is 1–999, money a whole sum > 0.
        if ($value === false || $value === 0 || ($value !== null && $code->isCount() && $value > 999)) {
            throw new TransitionNotAllowed(__($code->isCount() ? 'kpi.errors.bad_count_target' : 'kpi.errors.bad_target'));
        }

        $reason = self::reason($period, $reason);

        return DB::transaction(function () use ($actor, $person, $code, $period, $value, $reason): ?KpiPlan {
            $this->lockOpenMonth($period);

            return $this->write($actor, $person?->id, $code, $period, $value, $reason);
        });
    }

    /**
     * "Copy from last month": every plan of the previous month that this month does not have yet. Returns the count.
     *
     * @throws TransitionNotAllowed
     */
    public function copyFromPrevious(User $actor, string $period, ?string $reason = null): int
    {
        Gate::forUser($actor)->authorize('manage', KpiPlan::class);
        $this->checkPeriod($period);
        $reason = self::reason($period, $reason);

        return DB::transaction(function () use ($actor, $period, $reason): int {
            $this->lockOpenMonth($period);
            $existing = KpiPlan::query()->where('period', $period)->get()
                ->map(fn (KpiPlan $plan): string => ($plan->user_id ?? 0).'|'.$plan->kpi_code->value)->all();
            $copied = 0;

            foreach (KpiPlan::query()->where('period', KpiPeriods::previous($period))->orderBy('id')->get() as $plan) {
                if (in_array(($plan->user_id ?? 0).'|'.$plan->kpi_code->value, $existing, true)) {
                    continue;
                }

                $this->write($actor, $plan->user_id, $plan->kpi_code, $period, (int) round((float) $plan->target), $reason);
                $copied++;
            }

            return $copied;
        });
    }

    /**
     * True when a plan change for $period needs a reason (the month has started).
     */
    public static function needsReason(string $period): bool
    {
        return $period <= KpiPeriods::current();
    }

    private function write(User $actor, ?int $userId, KpiCode $code, string $period, ?int $value, ?string $reason): ?KpiPlan
    {
        $plan = KpiPlan::query()->where('user_key', $userId ?? 0)->where('kpi_code', $code)->where('period', $period)->lockForUpdate()->first();
        $old = $plan !== null ? (float) $plan->target : null;
        $new = $value !== null ? (float) $value : null;

        if ($old === $new) {
            return $plan;
        }

        if ($new === null) {
            $plan?->delete();
            $plan = null;
        } elseif ($plan === null) {
            $plan = KpiPlan::query()->create([
                'user_id' => $userId, 'kpi_code' => $code, 'period' => $period, 'target' => $new,
                'created_by' => $actor->id, 'updated_by' => $actor->id,
            ]);
        } else {
            $plan->forceFill(['target' => $new, 'updated_by' => $actor->id])->save();
        }

        KpiPlanChange::query()->create([
            'user_id' => $userId, 'kpi_code' => $code, 'period' => $period, 'old_target' => $old, 'new_target' => $new,
            'reason' => $reason, 'after_start' => self::needsReason($period), 'changed_by' => $actor->id,
        ]);

        return $plan;
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function checkPeriod(string $period): void
    {
        if (! KpiPeriods::isValid($period)) {
            throw new TransitionNotAllowed(__('kpi.errors.bad_period'));
        }

        if (KpiPeriods::isClosed($period)) {
            throw new TransitionNotAllowed(__('kpi.errors.month_closed', ['period' => $period]));
        }
    }

    /**
     * Lock the month row so a plan change and a month close never interleave; re-check it is open.
     *
     * @throws TransitionNotAllowed
     */
    private function lockOpenMonth(string $period): void
    {
        KpiPeriods::ensure($period);
        $month = KpiMonth::query()->where('period', $period)->lockForUpdate()->first();

        if ($month === null || $month->isClosed() || KpiPeriods::isBeforeStart($period)) {
            throw new TransitionNotAllowed(__('kpi.errors.month_closed', ['period' => $period]));
        }
    }

    /**
     * @throws TransitionNotAllowed
     */
    private static function reason(string $period, ?string $reason): ?string
    {
        $reason = trim((string) $reason);

        if (self::needsReason($period) && $reason === '') {
            throw TransitionNotAllowed::on('reason', __('kpi.errors.plan_reason_required'));
        }

        return $reason === '' ? null : mb_substr($reason, 0, 1000);
    }
}
