<?php

namespace App\Services\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentContributionSource;
use App\Enums\PaymentDirection;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\StatusChangeSource;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentContribution;
use App\Models\Payment;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\CreditPosition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Money in from investors (S12b review G9, C1, C2). Payments come from 1C only, so a contribution is an incoming
 * confirmed UZS 1C payment of the investor that finance links to a draft / active agreement (one payment = one
 * contribution). A linked payment is investment money: not client credit (CreditPosition), never auto-matched
 * (PaymentMatcher) and never allocated (PaymentAllocations). The 1C import holds back a payment that looks like an
 * investment ("Investor payment?"), and keeps a linked one's contribution in step with 1C (cancel, amount, payer).
 * Locks: company → payment → agreement.
 */
class InvestmentContributions
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * The import guard (G9; user 2026-11-18): an incoming payment is held as "Investor payment?" when its purpose
     * names an agreement (a standalone IA- token, even next to an invoice number), or when its payer has a draft /
     * active agreement and the payment names none of that payer's invoices (1C basis document = our client invoice,
     * or an INV- number of that company in the purpose). A payment naming its own invoice is matched as usual.
     */
    public static function looksLikeInvestment(Payment $payment): bool
    {
        if ($payment->direction !== PaymentDirection::Incoming) {
            return false;
        }

        if (preg_match('/(?<![\p{L}\p{N}])IA-/u', mb_strtoupper((string) $payment->purpose))) {
            return true;
        }

        return $payment->company_id !== null
            && Company::hasAgreementAcceptingContributions($payment->company_id)
            && ! self::namesOwnInvoice($payment);
    }

    /**
     * The payment points at one of its payer's client invoices: the 1C basis document, or an INV- number in the purpose.
     */
    public static function namesOwnInvoice(Payment $payment): bool
    {
        $own = fn () => ClientInvoice::query()->where('company_id', $payment->company_id);

        if (filled($payment->basis_external_id) && $own()->where('external_1c_id', $payment->basis_external_id)->exists()) {
            return true;
        }

        if (preg_match_all('/\bINV-\d{4}-\d{6}\b/u', mb_strtoupper((string) $payment->purpose), $found)) {
            return $own()->whereIn('number', array_unique($found[0]))->exists();
        }

        return false;
    }

    /**
     * Why $payment can't be linked to $agreement (null = it can).
     */
    public static function refusal(InvestmentAgreement $agreement, Payment $payment): ?string
    {
        return match (true) {
            $payment->trashed() || $payment->direction !== PaymentDirection::Incoming => __('investments.contributions.refused.not_incoming'),
            $payment->status !== PaymentStatus::Confirmed => __('investments.contributions.refused.not_confirmed'),
            strtoupper((string) $payment->currency) !== 'UZS' => __('investments.contributions.refused.foreign'),
            $payment->company_id !== $agreement->company_id => __('investments.contributions.refused.other_company'),
            $payment->investment_agreement_id !== null => __('investments.contributions.refused.already_linked', [
                'number' => InvestmentAgreement::query()->whereKey($payment->investment_agreement_id)->value('number'),
            ]),
            $payment->allocations()->active()->exists() => __('investments.contributions.refused.allocated'),
            default => null,
        };
    }

    /**
     * Link an incoming payment as a contribution (finance / admin). Clears the "Investor payment?" flag. Refused when
     * a refund holds part of the money (the company's credit would go below 0).
     *
     * @throws TransitionNotAllowed
     */
    public function link(InvestmentAgreement $agreement, Payment $payment, User $actor): InvestmentContribution
    {
        Gate::forUser($actor)->authorize('manageContributions', $agreement);

        return DB::transaction(function () use ($agreement, $payment, $actor): InvestmentContribution {
            Company::withTrashed()->whereKey($agreement->company_id)->lockForUpdate()->first();
            $lockedPayment = Payment::withTrashed()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manageContributions', $locked);

            if (($refusal = self::refusal($locked, $lockedPayment)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            // While flagged "Investor payment?" the payment isn't credit yet, so nothing is taken from the client.
            $creditPart = $lockedPayment->review_flag === PaymentReviewFlag::InvestorPayment ? 0.0 : (float) $lockedPayment->unallocated_amount;

            if ($creditPart > 0 && CreditPosition::credit($locked->company_id) - $creditPart < 0) {
                throw new TransitionNotAllowed(__('investments.contributions.refused.held_by_refund', ['amount' => OfferDocument::money(CreditPosition::credit($locked->company_id))]));
            }

            $contribution = $locked->contributions()->create([
                'payment_id' => $lockedPayment->id,
                'source' => InvestmentContributionSource::Payment,
                'amount' => DocumentTotals::wholeSum((float) $lockedPayment->amount),
                'received_on' => ($lockedPayment->paid_at ?? $lockedPayment->document_date ?? now())->toDateString(),
                'created_by' => $actor->id,
            ]);

            $flag = $lockedPayment->review_flag;
            $lockedPayment->forceFill([
                'investment_agreement_id' => $locked->id,
                'review_flag' => $flag === PaymentReviewFlag::InvestorPayment ? null : $flag,
                'auto_matched_at' => $lockedPayment->auto_matched_at ?? now(),
            ])->save();

            $this->history->event($lockedPayment, $lockedPayment->status, DocumentHistoryEvent::InvestmentLinked, $actor, null, null, ['agreement' => $locked->number]);
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::ContributionLinked, $actor, null, null, [
                'payment' => $lockedPayment->number, 'amount' => (float) $contribution->amount,
            ]);

            return $contribution;
        });
    }

    /**
     * Unlink (finance / admin, reason): the row is deleted, the payment becomes ordinary client money again (credit,
     * manual allocation; not auto-matched again). Only while the agreement still takes money in.
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function unlink(InvestmentContribution $contribution, User $actor, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('investments.errors.reason_required')]);
        }

        $agreement = $contribution->agreement;
        Gate::forUser($actor)->authorize('manageContributions', $agreement);

        if ($contribution->source !== InvestmentContributionSource::Payment) {
            throw new TransitionNotAllowed(__('investments.contributions.refused.rollover'));
        }

        DB::transaction(function () use ($contribution, $agreement, $actor, $reason): void {
            Company::withTrashed()->whereKey($agreement->company_id)->lockForUpdate()->first();
            $payment = Payment::withTrashed()->whereKey($contribution->payment_id)->lockForUpdate()->first();
            $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manageContributions', $locked);

            $row = InvestmentContribution::query()->whereKey($contribution->id)->lockForUpdate()->first();

            if ($row === null) {
                return;
            }

            $row->delete();

            if ($payment !== null) {
                $payment->forceFill(['investment_agreement_id' => null])->save();
                $this->history->event($payment, $payment->status, DocumentHistoryEvent::InvestmentUnlinked, $actor, $reason, null, ['agreement' => $locked->number]);
            }

            $this->history->event($locked, $locked->status, DocumentHistoryEvent::ContributionUnlinked, $actor, $reason, null, [
                'payment' => $payment?->number, 'amount' => (float) $row->amount,
            ]);
        });
    }

    /**
     * The 1C import changed a linked payment (inside the import's transaction, payment locked). Cancelled → the
     * contribution is cancelled (posted again → restored); amount changed → the contribution follows (a lower amount
     * is flagged by the caller); payer changed → the link is removed. Each is logged on the agreement.
     *
     * @param  array{status: PaymentStatus, amount: float, company_id: ?int}  $before
     */
    public function syncFromOneC(Payment $payment, array $before): void
    {
        if ($payment->investment_agreement_id === null) {
            return;
        }

        $agreement = InvestmentAgreement::query()->whereKey($payment->investment_agreement_id)->lockForUpdate()->first();
        $contribution = InvestmentContribution::query()->where('payment_id', $payment->id)->lockForUpdate()->first();

        if ($agreement === null) {
            return;
        }

        $log = fn (string $change, array $meta = []) => $this->history->event($agreement, $agreement->status, DocumentHistoryEvent::ContributionChangedInOneC, null, null,
            StatusChangeSource::OneC, ['payment' => $payment->number, 'change' => $change] + $meta);

        if ($payment->company_id !== $agreement->company_id) {
            $contribution?->delete();
            $payment->forceFill(['investment_agreement_id' => null])->save();
            $log('payer_changed');

            return;
        }

        if ($contribution === null) {
            return;
        }

        if ($payment->status !== PaymentStatus::Confirmed && $contribution->cancelled_at === null) {
            $contribution->forceFill(['cancelled_at' => now(), 'cancel_reason' => __('investments.contributions.cancelled_in_1c')])->save();
            $log('cancelled', ['amount' => (float) $contribution->amount]);
        } elseif ($payment->status === PaymentStatus::Confirmed && $contribution->cancelled_at !== null) {
            $contribution->forceFill(['cancelled_at' => null, 'cancel_reason' => null])->save();
            $log('restored', ['amount' => (float) $contribution->amount]);
        }

        $amount = DocumentTotals::wholeSum((float) $payment->amount);

        if ($amount !== DocumentTotals::wholeSum((float) $contribution->amount)) {
            $old = (float) $contribution->amount;
            $contribution->forceFill(['amount' => $amount])->save();
            $log('amount', ['old' => $old, 'new' => $amount]);
        }
    }
}
