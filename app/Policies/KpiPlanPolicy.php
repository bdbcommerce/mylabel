<?php

namespace App\Policies;

use App\Models\KpiPlan;
use App\Models\User;
use App\Services\Kpi\KpiAccess;

/**
 * KPI plans (S15a review §6): everyone with kpi.view reads their own plans, admin + finance all; only kpi.manage (admin)
 * sets them (App\Services\Kpi\KpiPlans).
 */
class KpiPlanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('kpi.view');
    }

    public function view(User $user, KpiPlan $plan): bool
    {
        return KpiAccess::canView($user, $plan->user_id);
    }

    public function manage(User $user): bool
    {
        return $user->can('kpi.manage');
    }
}
