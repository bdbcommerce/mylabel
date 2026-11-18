<?php

namespace App\Services\Investments;

use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentSettlementStatus;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentCarryWriteoff;
use App\Models\InvestmentPayout;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Waiting for me" queues of S12b (spec §2): the one sidebar badge, the section sub-nav counts and the queue chips.
 *  - admin (investments.approve): agreements waiting for activation, settlements waiting for approval, write-offs
 *    waiting, payouts requested;
 *  - finance (investments.manage): settlements due (ended agreements without a confirmed settlement, run-off ones whose
 *    date has come) and aged carry items without a proposal. A user with both sees the union once.
 */
class InvestmentQueues
{
    /**
     * @param  Builder<InvestmentAgreement>  $query
     */
    public static function awaiting(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('status', InvestmentAgreementStatus::Draft)->whereNotNull('submitted_at'))
            ->orWhereHas('settlements', fn (Builder $query) => $query->where('status', InvestmentSettlementStatus::Confirmed)));
    }

    /**
     * @param  Builder<InvestmentAgreement>  $query
     */
    public static function due(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('status', InvestmentAgreementStatus::Ended)
                ->whereDoesntHave('settlements', fn (Builder $query) => $query->whereIn('status', [InvestmentSettlementStatus::Confirmed, InvestmentSettlementStatus::Approved])))
            ->orWhere(fn (Builder $query) => $query->where('status', InvestmentAgreementStatus::RunOff)
                ->where('run_off_next_settlement_on', '<=', today()->toDateString())
                ->whereDoesntHave('settlements', fn (Builder $query) => $query->where('status', InvestmentSettlementStatus::Confirmed))));
    }

    /**
     * @param  Builder<InvestmentCarryItem>  $query
     */
    public static function agedWithoutProposal(Builder $query): void
    {
        $query->aged()->whereDoesntHave('writeoffs', fn (Builder $query) => $query->whereNull('approved_at')->whereNull('rejected_at'));
    }

    /**
     * @param  Builder<InvestmentCarryItem>  $query
     */
    public static function proposed(Builder $query): void
    {
        $query->whereHas('writeoffs', fn (Builder $query) => $query->whereNull('approved_at')->whereNull('rejected_at'));
    }

    /**
     * @return array{agreements: int, carry: int, payouts: int, total: int, warn: bool}
     */
    public static function for(User $user): array
    {
        $agreements = 0;
        $carry = 0;
        $payouts = 0;
        $warn = false;

        if ($user->can('investments.approve')) {
            $agreements += InvestmentAgreement::query()->tap(fn ($query) => self::awaiting($query))->count();
            $carry += InvestmentCarryWriteoff::query()->whereNull('approved_at')->whereNull('rejected_at')->count();
            $payouts += InvestmentPayout::query()->where('status', InvestmentPayoutStatus::Requested)->count();
        }

        if ($user->can('investments.manage')) {
            $due = InvestmentAgreement::query()->tap(fn ($query) => self::due($query))->count();
            $agreements += $due;
            $carry += InvestmentCarryItem::query()->tap(fn ($query) => self::agedWithoutProposal($query))->count();
            $warn = $due > 0 && ! $user->can('investments.approve');
        }

        return ['agreements' => $agreements, 'carry' => $carry, 'payouts' => $payouts, 'total' => $agreements + $carry + $payouts, 'warn' => $warn];
    }
}
