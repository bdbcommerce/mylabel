<?php

namespace App\Policies;

use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentCarryStatus;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Carry items (S12b §8.9, spec §3.4): finance proposes a write-off of an open item whose holder is not closed or
 * cancelled. 404 without investments.view.
 */
class InvestmentCarryItemPolicy
{
    public function view(User $user, InvestmentCarryItem $item): Response
    {
        return $user->can('investments.view') ? Response::allow() : Response::denyAsNotFound();
    }

    public function proposeWriteoff(User $user, InvestmentCarryItem $item): Response
    {
        $holder = InvestmentAgreement::query()->find($item->holderId());

        return InvestmentSettlementPolicy::allowIf($user, $user->can('investments.manage') && $item->status === InvestmentCarryStatus::Open
            && $holder !== null && ! in_array($holder->status, [InvestmentAgreementStatus::Closed, InvestmentAgreementStatus::Cancelled], true));
    }
}
