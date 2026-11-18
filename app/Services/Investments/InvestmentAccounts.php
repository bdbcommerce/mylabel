<?php

namespace App\Services\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentContributionSource;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentPayoutType;
use App\Enums\InvestmentPrincipalTerms;
use App\Enums\InvestmentSettlementStatus;
use App\Enums\StatusChangeSource;
use App\Models\DocumentSequence;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentContribution;
use App\Models\InvestmentPayout;
use App\Models\InvestmentSettlement;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\StatusRecorder;
use Illuminate\Validation\ValidationException;

/**
 * What an agreement owes its investor and when it is finished (S12b review §2.1, §2.2, §8.5, §8.8, G18, U3):
 *  - profit cap = Σ approved settlements' investor share − profit payouts (no profit payout before an approved
 *    settlement);
 *  - principal cap = Σ approved settlements' released principal − principal returns − rollovers;
 *    a payout uses its amount while requested / approved, what 1C paid (+ withholding) once paid, nothing when cancelled;
 *  - rollover (principal terms "roll over"): released principal moves to the active renewal as a contribution, through
 *    a paid rollover payout (no cash, no 1C);
 *  - closed (derived): settled, nothing unapproved, nothing held, nothing owed; the chain's loss balance lapses when no
 *    renewal follows (§8.8, never charged to principal). It reverts when that stops being true (a 1C cancel).
 */
class InvestmentAccounts
{
    public function __construct(private StatusRecorder $history) {}

    public static function profitCap(InvestmentAgreement $agreement): float
    {
        $earned = (float) $agreement->settlements()->where('status', InvestmentSettlementStatus::Approved)->sum('investor_share');

        return max(0.0, DocumentTotals::wholeSum($earned - self::used($agreement, [InvestmentPayoutType::ProfitShare])));
    }

    public static function principalCap(InvestmentAgreement $agreement): float
    {
        $released = (float) $agreement->settlements()->where('status', InvestmentSettlementStatus::Approved)->sum('principal_released');

        return max(0.0, DocumentTotals::wholeSum($released - self::used($agreement, [InvestmentPayoutType::PrincipalReturn, InvestmentPayoutType::Rollover])));
    }

    /**
     * @param  list<InvestmentPayoutType>  $types
     */
    public static function used(InvestmentAgreement $agreement, array $types, ?string $exceptPayoutId = null): float
    {
        return (float) $agreement->payouts()->whereIn('type', $types)->where('status', '!=', InvestmentPayoutStatus::Cancelled)
            ->when($exceptPayoutId !== null, fn ($query) => $query->whereKeyNot($exceptPayoutId))
            ->get()
            ->sum(fn (InvestmentPayout $payout): float => self::consumed($payout));
    }

    public static function consumed(InvestmentPayout $payout): float
    {
        return match ($payout->status) {
            InvestmentPayoutStatus::Cancelled => 0.0,
            InvestmentPayoutStatus::Paid => $payout->type === InvestmentPayoutType::Rollover
                ? (float) $payout->amount
                : min((float) $payout->amount, (float) $payout->paid_amount + (float) $payout->tax_withheld),
            default => (float) $payout->amount,
        };
    }

    /**
     * Roll the released principal of $agreement over into its active renewal (principal terms roll_over). Called after a
     * settlement is approved and when a renewal is activated. Returns the rollover payout, if any.
     */
    public function rollOver(InvestmentAgreement $agreement, ?User $actor): ?InvestmentPayout
    {
        if ($agreement->principal_terms !== InvestmentPrincipalTerms::RollOver) {
            return null;
        }

        $renewal = $agreement->renewal()->where('status', InvestmentAgreementStatus::Active)->first();
        $amount = self::principalCap($agreement);

        if ($renewal === null || $amount <= 0) {
            return null;
        }

        $settlement = $agreement->settlements()->where('status', InvestmentSettlementStatus::Approved)->latest('approved_at')->first();
        $payout = InvestmentPayout::query()->create([
            'number' => DocumentSequence::next('investment_payout'), 'status' => InvestmentPayoutStatus::Paid, 'type' => InvestmentPayoutType::Rollover,
            'investment_agreement_id' => $agreement->id, 'company_id' => $agreement->company_id, 'investment_settlement_id' => $settlement?->id,
            'created_by' => $actor?->id, 'amount' => $amount, 'tax_withheld' => 0, 'net_amount' => $amount, 'paid_amount' => $amount,
            'currency' => 'UZS', 'paid_at' => now(), 'notes' => $renewal->number,
        ]);
        $this->history->record($payout, null, InvestmentPayoutStatus::Paid, $actor, null, $actor === null ? StatusChangeSource::System : null, ['renewal' => $renewal->number]);
        $contribution = $renewal->contributions()->create([
            'source' => InvestmentContributionSource::Rollover, 'rollover_payout_id' => $payout->id, 'amount' => $amount,
            'received_on' => today(), 'created_by' => $actor?->id,
        ]);
        $this->history->event($renewal, $renewal->status, DocumentHistoryEvent::ContributionLinked, $actor, null, null, ['payout' => $payout->number, 'amount' => $amount]);

        if ($settlement !== null) {
            $snapshot = (array) $settlement->snapshot;
            $snapshot['applied'][] = ['op' => 'rollover', 'payout_id' => $payout->id, 'contribution_id' => $contribution->id, 'to_agreement_id' => $renewal->id];
            $settlement->forceFill(['snapshot' => $snapshot])->save();
        }

        return $payout;
    }

    /**
     * @param  array<string, mixed>  $change
     */
    public function undoRollOver(array $change): void
    {
        InvestmentContribution::query()->whereKey($change['contribution_id'])->delete();
        InvestmentPayout::query()->whereKey($change['payout_id'])->update(['status' => InvestmentPayoutStatus::Cancelled->value, 'cancelled_at' => now(),
            'cancel_reason' => __('investments.settlements.reopened')]);
    }

    /**
     * Closed when settled, no settlement unapproved, nothing held, nothing owed; back to settled otherwise.
     */
    public function deriveClosed(InvestmentAgreement $agreement): void
    {
        if (! in_array($agreement->status, [InvestmentAgreementStatus::Settled, InvestmentAgreementStatus::Closed], true)) {
            return;
        }

        $done = ! $agreement->settlements()->where('status', '!=', InvestmentSettlementStatus::Approved)->exists()
            && ! InvestmentCarryItem::query()->where('status', InvestmentCarryStatus::Open)
                ->where(fn ($query) => $query->where('to_agreement_id', $agreement->id)->orWhere(fn ($query) => $query->where('from_agreement_id', $agreement->id)->whereNull('to_agreement_id')))
                ->exists()
            && self::profitCap($agreement) <= 0 && self::principalCap($agreement) <= 0
            && ! $agreement->payouts()->whereIn('status', [InvestmentPayoutStatus::Requested, InvestmentPayoutStatus::Approved])->exists();

        if ($done && $agreement->status === InvestmentAgreementStatus::Settled) {
            $agreement->forceFill(['status' => InvestmentAgreementStatus::Closed, 'closed_at' => now()])->save();
            $this->history->record($agreement, InvestmentAgreementStatus::Settled, InvestmentAgreementStatus::Closed, null, null, StatusChangeSource::System);
            $this->lapseLoss($agreement);
        } elseif (! $done && $agreement->status === InvestmentAgreementStatus::Closed) {
            $agreement->forceFill(['status' => InvestmentAgreementStatus::Settled, 'closed_at' => null])->save();
            $this->history->record($agreement, InvestmentAgreementStatus::Closed, InvestmentAgreementStatus::Settled, null, null, StatusChangeSource::System);
            $agreement->settlements()->where('loss_lapsed', '>', 0)->update(['loss_lapsed' => 0]);
        }
    }

    /**
     * §8.8: the chain ends (no renewal that isn't cancelled) → the remaining loss balance lapses, logged on the last
     * settlement; never taken from principal.
     */
    private function lapseLoss(InvestmentAgreement $agreement): void
    {
        if ($agreement->renewal()->where('status', '!=', InvestmentAgreementStatus::Cancelled)->exists()) {
            return;
        }

        $last = InvestmentSettlement::query()->where('chain_root_id', $agreement->chainRootId())->where('status', InvestmentSettlementStatus::Approved)
            ->orderByDesc('approved_at')->orderByDesc('id')->first();

        if ($last !== null && (float) $last->loss_carried_forward > 0) {
            $last->forceFill(['loss_lapsed' => $last->loss_carried_forward])->save();
            $this->history->event($agreement, InvestmentAgreementStatus::Closed, DocumentHistoryEvent::LossLapsed, null, null, StatusChangeSource::System, ['amount' => (float) $last->loss_carried_forward]);
        }
    }

    /**
     * Whole UZS from what was typed (spaces allowed); a leading minus only when $signed. Empty = null, else false.
     */
    public static function parseSum(mixed $value, bool $signed = false): int|false|null
    {
        $text = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', (string) $value);
        $text = str_replace('−', '-', (string) $text);

        if ($text === '') {
            return null;
        }

        return preg_match($signed ? '/^-?\d{1,13}$/' : '/^\d{1,13}$/', $text) ? (int) $text : false;
    }

    /**
     * @throws ValidationException
     */
    public static function requiredText(string $text, string $field, int $max = 500): string
    {
        $text = trim($text);

        if ($text === '') {
            throw ValidationException::withMessages([$field => __('investments.errors.reason_required')]);
        }

        if (mb_strlen($text) > $max) {
            throw ValidationException::withMessages([$field => __('investments.errors.too_long', ['max' => $max])]);
        }

        return $text;
    }
}
