<?php

namespace App\Policies;

use App\Enums\RefundStatus;
use App\Models\Company;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Refunds (S11 review §2.3, §7): admin and finance only (refunds.view / refunds.manage). Create from a client's
 * unallocated credit; cancel while requested. D5 and the credit are checked in RefundWorkflow under lock.
 */
class RefundPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('refunds.view');
    }

    public function view(User $user, Refund $refund): bool
    {
        return $user->can('refunds.view');
    }

    public function create(User $user, ?Company $company = null): bool
    {
        return $user->can('refunds.manage') && ($company === null || $company->is_client);
    }

    public function cancel(User $user, Refund $refund): Response
    {
        if (! $user->can('refunds.manage')) {
            return Response::deny();
        }

        return $refund->status === RefundStatus::Requested
            ? Response::allow()
            : Response::deny(__('crm.documents.errors.wrong_status', ['status' => $refund->status->label()]));
    }
}
