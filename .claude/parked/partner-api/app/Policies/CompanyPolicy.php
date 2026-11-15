<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Company abilities that depend on the record, not only the permission.
 */
class CompanyPolicy
{
    /**
     * Partner price API (user, 2026-10-29): partner-api.manage, plus either an unscoped role
     * (crm.document_visibility.partner_api: admin) or being the company's own manager (companies.manager_id).
     * Anyone else gets a 403.
     */
    public function managePartnerApi(User $user, Company $company): Response
    {
        if (! $user->can('partner-api.manage')) {
            return Response::deny();
        }

        if ($user->hasAnyRole(config('crm.document_visibility.partner_api', ['admin']))) {
            return Response::allow();
        }

        return $company->manager_id !== null && $company->manager_id === $user->id ? Response::allow() : Response::deny();
    }
}
