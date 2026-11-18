<?php

namespace App\Policies;

use App\Models\InvestmentCarryWriteoff;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Write-off proposals (S12b §8.9, B4): an admin approves (never their own proposal unless the sole admin) or rejects
 * with a comment, while the proposal waits. 404 without investments.view.
 */
class InvestmentCarryWriteoffPolicy
{
    public function view(User $user, InvestmentCarryWriteoff $writeoff): Response
    {
        return $user->can('investments.view') ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Add or replace the supporting document: finance / admin while the proposal waits.
     */
    public function attachDocument(User $user, InvestmentCarryWriteoff $writeoff): Response
    {
        return InvestmentSettlementPolicy::allowIf($user, $user->can('investments.manage') && self::waiting($writeoff));
    }

    public function approve(User $user, InvestmentCarryWriteoff $writeoff): Response
    {
        return InvestmentSettlementPolicy::allowIf($user, $user->can('investments.approve') && self::waiting($writeoff)
            && ((int) $writeoff->proposed_by !== $user->id || PriceAgreementPolicy::isSoleAdmin($user)));
    }

    public function reject(User $user, InvestmentCarryWriteoff $writeoff): Response
    {
        return InvestmentSettlementPolicy::allowIf($user, $user->can('investments.approve') && self::waiting($writeoff));
    }

    private static function waiting(InvestmentCarryWriteoff $writeoff): bool
    {
        return $writeoff->approved_at === null && $writeoff->rejected_at === null;
    }
}
