<?php

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;

/**
 * Payments come from 1C only (S11): admin and finance see them (payments.view) and apply them to invoices, remove
 * allocations and mark review flags as reviewed (payments.manage). Nobody else opens a payment page; sales managers
 * see allocations only on the invoices they may open.
 */
class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('payments.view');
    }

    public function view(User $user, Payment $payment): bool
    {
        return $user->can('payments.view');
    }

    public function allocate(User $user, Payment $payment): bool
    {
        return $user->can('payments.manage');
    }
}
