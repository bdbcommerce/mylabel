<?php

namespace App\Policies;

use App\Models\KpiMonth;
use App\Models\User;
use App\Services\Kpi\KpiAccess;

/**
 * KPI months (S15a review §3.3, §6, U6): kpi.close (finance, admin) closes; admin + finance read everyone's figures,
 * the company row, the ticket mix and the export of a closed month.
 */
class KpiMonthPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('kpi.view');
    }

    public function viewAll(User $user): bool
    {
        return KpiAccess::seesAll($user);
    }

    public function close(User $user): bool
    {
        return $user->can('kpi.close');
    }

    public function export(User $user, ?KpiMonth $month = null): bool
    {
        return KpiAccess::seesAll($user) && ($month === null || $month->isClosed());
    }
}
