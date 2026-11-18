<?php

namespace App\Policies;

use App\Enums\InvestmentSettlementStatus;
use App\Models\InvestmentSettlement;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Settlements (S12b review §2.1, spec §3.3): finance (investments.manage) recomputes, enters its figures and confirms a
 * draft; an admin (investments.approve) sends a confirmed one back or approves it, never one they confirmed unless
 * they are the sole admin (self_approved); an admin reopens an approved one (the workflow checks it is the chain's
 * latest and untouched). Without investments.view everything answers 404.
 */
class InvestmentSettlementPolicy
{
    public function view(User $user, InvestmentSettlement $settlement): Response
    {
        return $user->can('investments.view') ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, InvestmentSettlement $settlement): Response
    {
        return self::allowIf($user, $user->can('investments.manage') && $settlement->status === InvestmentSettlementStatus::Draft);
    }

    public function confirm(User $user, InvestmentSettlement $settlement): Response
    {
        return $this->update($user, $settlement);
    }

    /**
     * May decide at all (Send back works; Approve shows, possibly disabled with the own-confirmation reason).
     */
    public function decide(User $user, InvestmentSettlement $settlement): Response
    {
        return self::allowIf($user, $user->can('investments.approve') && $settlement->status === InvestmentSettlementStatus::Confirmed);
    }

    public function sendBack(User $user, InvestmentSettlement $settlement): Response
    {
        return $this->decide($user, $settlement);
    }

    public function approve(User $user, InvestmentSettlement $settlement): Response
    {
        return self::allowIf($user, $user->can('investments.approve') && $settlement->status === InvestmentSettlementStatus::Confirmed
            && ((int) $settlement->confirmed_by !== $user->id || PriceAgreementPolicy::isSoleAdmin($user)));
    }

    public function reopen(User $user, InvestmentSettlement $settlement): Response
    {
        return self::allowIf($user, $user->can('investments.approve') && $settlement->status === InvestmentSettlementStatus::Approved);
    }

    /**
     * 404 without investments.view, a plain 403 otherwise.
     */
    public static function allowIf(User $user, bool $allowed): Response
    {
        if (! $user->can('investments.view')) {
            return Response::denyAsNotFound();
        }

        return $allowed ? Response::allow() : Response::deny();
    }
}
