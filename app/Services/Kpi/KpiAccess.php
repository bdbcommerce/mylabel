<?php

namespace App\Services\Kpi;

use App\Models\User;

/**
 * Who reads which KPI data (S15a U6): every staff role holds kpi.view and reads only their own rows, plans and scores;
 * admin + finance (crm.document_visibility.kpi) read everyone's, the company figures, the ticket mix and the export.
 */
class KpiAccess
{
    public static function seesAll(User $user): bool
    {
        return $user->can('kpi.view') && $user->hasAnyRole(config('crm.document_visibility.kpi', []));
    }

    /**
     * May $viewer read the KPI data of $subjectId (null = the company / unassigned figures)?
     */
    public static function canView(User $viewer, ?int $subjectId): bool
    {
        if (! $viewer->can('kpi.view')) {
            return false;
        }

        return self::seesAll($viewer) || ($subjectId !== null && $subjectId === $viewer->id);
    }
}
