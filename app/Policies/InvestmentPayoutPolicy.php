<?php

namespace App\Policies;

use App\Enums\InvestmentPayoutStatus;
use App\Models\InvestmentPayout;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Investment payouts (S12b review §2.2, spec §3.5): finance requests (agreement ability requestPayout) and links the
 * 1C payment of an approved payout; an admin approves (never their own request unless the sole admin) and cancels
 * requested / approved ones; the requester cancels their own while requested. Never once paid; rollovers are system
 * records. 404 without investments.view.
 */
class InvestmentPayoutPolicy
{
    public function view(User $user, InvestmentPayout $payout): Response
    {
        return $user->can('investments.view') ? Response::allow() : Response::denyAsNotFound();
    }

    public function decide(User $user, InvestmentPayout $payout): Response
    {
        return InvestmentSettlementPolicy::allowIf($user, $user->can('investments.approve') && $payout->status === InvestmentPayoutStatus::Requested);
    }

    public function approve(User $user, InvestmentPayout $payout): Response
    {
        return InvestmentSettlementPolicy::allowIf($user, $user->can('investments.approve') && $payout->status === InvestmentPayoutStatus::Requested
            && ((int) $payout->created_by !== $user->id || PriceAgreementPolicy::isSoleAdmin($user)));
    }

    public function cancel(User $user, InvestmentPayout $payout): Response
    {
        $admin = $user->can('investments.approve') && in_array($payout->status, [InvestmentPayoutStatus::Requested, InvestmentPayoutStatus::Approved], true);
        $requester = $user->can('investments.manage') && $payout->status === InvestmentPayoutStatus::Requested && (int) $payout->created_by === $user->id;

        return InvestmentSettlementPolicy::allowIf($user, $admin || $requester);
    }

    public function linkPayment(User $user, InvestmentPayout $payout): Response
    {
        return InvestmentSettlementPolicy::allowIf($user, $user->can('investments.manage') && $payout->status === InvestmentPayoutStatus::Approved);
    }
}
