<?php

namespace App\Policies;

use App\Models\KpiEntry;
use App\Models\User;
use App\Services\Kpi\KpiAccess;

/**
 * KPI ledger rows (S15a U6): every staff role (kpi.view) reads its own rows; admin + finance read all. Nobody creates,
 * edits or deletes a row by hand (KpiEvaluator is the only writer).
 */
class KpiEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('kpi.view');
    }

    public function view(User $user, KpiEntry $entry): bool
    {
        return KpiAccess::canView($user, $entry->user_id);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, KpiEntry $entry): bool
    {
        return false;
    }

    public function delete(User $user, KpiEntry $entry): bool
    {
        return false;
    }
}
