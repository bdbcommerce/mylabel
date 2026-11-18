<?php

namespace App\Services\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentPayoutType;
use App\Enums\InvestmentSettlementStatus;
use App\Enums\PaymentDirection;
use App\Enums\PaymentStatus;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\DocumentSequence;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentPayout;
use App\Models\Payment;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\RefundWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Investment payouts IPY-YYYY-NNNNNN (S12b review §2.2, G16, G18, G20, G22; spec §3.5, B8, B10, B11):
 *  - request (finance): profit share (≤ approved shares − profit payouts; none before an approved settlement) or
 *    principal return (≤ released principal − returns − rollovers, also during run-off); whole sums; optional
 *    withholding tax → net; one of the investor's own bank accounts, snapshotted, refused when the requester changed
 *    it in the last 30 days (as refunds, D5);
 *  - approve (admin, never the requester unless the sole admin); cancel (requester while requested, admin while
 *    requested / approved; never once paid);
 *  - paid only through a 1C outgoing payment: linked by finance, or by the 1C import (IPY number in the purpose);
 *    1C cancelling that payment puts it back to approved. Paid less = the rest is free to request again.
 * Rollover payouts are written by InvestmentAccounts::rollOver (no cash, no 1C).
 */
class InvestmentPayoutWorkflow
{
    public function __construct(private StatusRecorder $history, private InvestmentAccounts $accounts) {}

    /**
     * @param  array{type: string|InvestmentPayoutType, amount: mixed, tax_withheld?: mixed, company_bank_account_id: int|string|null, notes?: ?string}  $data
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function request(InvestmentAgreement $agreement, User $actor, array $data): InvestmentPayout
    {
        Gate::forUser($actor)->authorize('requestPayout', $agreement);
        $type = $data['type'] instanceof InvestmentPayoutType ? $data['type'] : InvestmentPayoutType::tryFrom((string) $data['type']);
        $amount = InvestmentAccounts::parseSum($data['amount'] ?? null);
        $tax = InvestmentAccounts::parseSum($data['tax_withheld'] ?? null) ?? 0;
        $errors = [];

        if (! in_array($type, [InvestmentPayoutType::ProfitShare, InvestmentPayoutType::PrincipalReturn], true)) {
            $errors['type'] = __('investments.payouts.errors.type');
        }

        if (! is_int($amount) || $amount <= 0) {
            $errors['amount'] = __('investments.errors.amount');
        }

        if ($tax === false || (is_int($amount) && $tax > $amount)) {
            $errors['tax_withheld'] = __('investments.payouts.errors.tax');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($agreement, $actor, $data, $type, $amount, $tax): InvestmentPayout {
            $company = Company::withTrashed()->whereKey($agreement->company_id)->lockForUpdate()->firstOrFail();
            $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('requestPayout', $locked);
            $cap = $type === InvestmentPayoutType::ProfitShare ? InvestmentAccounts::profitCap($locked) : InvestmentAccounts::principalCap($locked);

            if ($amount > $cap) {
                throw TransitionNotAllowed::on('amount', __('investments.payouts.errors.over_cap', ['amount' => OfferDocument::money($cap)]));
            }

            $account = CompanyBankAccount::query()->where('company_id', $company->id)->find($data['company_bank_account_id'] ?? null);

            if ($account === null) {
                throw TransitionNotAllowed::on('company_bank_account_id', __('investments.payouts.errors.account'));
            }

            if (($refusal = RefundWorkflow::accountRefusal($account, $actor)) !== null) {
                throw TransitionNotAllowed::on('company_bank_account_id', $refusal);
            }

            $settlement = $locked->settlements()->where('status', InvestmentSettlementStatus::Approved)->latest('approved_at')->first();
            $payout = InvestmentPayout::query()->create([
                'number' => DocumentSequence::next('investment_payout'), 'status' => InvestmentPayoutStatus::Requested, 'type' => $type,
                'investment_agreement_id' => $locked->id, 'company_id' => $company->id, 'investment_settlement_id' => $settlement?->id,
                'created_by' => $actor->id, 'amount' => $amount, 'tax_withheld' => $tax, 'net_amount' => $amount - $tax, 'currency' => 'UZS',
                'company_bank_account_id' => $account->id, 'bank_account_snapshot' => RefundWorkflow::snapshot($account, $company),
                'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
            ]);
            $this->history->record($payout, null, InvestmentPayoutStatus::Requested, $actor, null, null, ['agreement' => $locked->number, 'cap' => $cap]);

            return $payout;
        });
    }

    /**
     * @throws TransitionNotAllowed
     */
    public function approve(InvestmentPayout $payout, User $actor): InvestmentPayout
    {
        $this->authorizeApprove($payout, $actor);

        return DB::transaction(function () use ($payout, $actor): InvestmentPayout {
            $locked = $this->lock($payout);
            $this->authorizeApprove($locked, $actor);
            $self = (int) $locked->created_by === $actor->id;
            $locked->forceFill(['status' => InvestmentPayoutStatus::Approved, 'approved_by' => $actor->id, 'approved_at' => now(), 'self_approved' => $self])->save();
            $this->history->record($locked, InvestmentPayoutStatus::Requested, InvestmentPayoutStatus::Approved, $actor, null, null,
                $self ? ['self_approved' => true] : null, $self ? DocumentHistoryEvent::SelfApproved : DocumentHistoryEvent::Approved);

            return $locked;
        });
    }

    /**
     * @throws TransitionNotAllowed|ValidationException
     */
    public function cancel(InvestmentPayout $payout, User $actor, string $reason): InvestmentPayout
    {
        $reason = InvestmentAccounts::requiredText($reason, 'reason');
        Gate::forUser($actor)->authorize('cancel', $payout);

        return DB::transaction(function () use ($payout, $actor, $reason): InvestmentPayout {
            $locked = $this->lock($payout);
            Gate::forUser($actor)->authorize('cancel', $locked);
            $from = $locked->status;
            $locked->forceFill(['status' => InvestmentPayoutStatus::Cancelled, 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();
            $this->history->record($locked, $from, InvestmentPayoutStatus::Cancelled, $actor, $reason);
            $this->accounts->deriveClosed($locked->agreement);

            return $locked;
        });
    }

    /**
     * Finance links an outgoing 1C payment to an approved payout (spec §3.5).
     *
     * @throws TransitionNotAllowed
     */
    public function linkPayment(InvestmentPayout $payout, Payment $payment, User $actor): InvestmentPayout
    {
        Gate::forUser($actor)->authorize('linkPayment', $payout);

        return DB::transaction(function () use ($payout, $payment, $actor): InvestmentPayout {
            $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $locked = $this->lock($payout);
            Gate::forUser($actor)->authorize('linkPayment', $locked);

            if (($refusal = self::paymentRefusal($locked, $lockedPayment)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            $this->markPaid($locked, $lockedPayment, $actor);

            return $locked;
        });
    }

    /**
     * The 1C import: a confirmed outgoing payment naming an approved payout (IPY number in the purpose, or the payout's
     * 1C id as basis) pays it. Inside the import's transaction.
     */
    public function matchFromOneC(Payment $payment): void
    {
        if ($payment->direction !== PaymentDirection::Outgoing || $payment->status !== PaymentStatus::Confirmed || $payment->investment_agreement_id !== null) {
            return;
        }

        $payout = filled($payment->basis_external_id) ? InvestmentPayout::query()->where('external_1c_id', $payment->basis_external_id)->first() : null;

        if ($payout === null && preg_match('/\bIPY-\d{4}-\d{6}\b/u', mb_strtoupper((string) $payment->purpose), $match)) {
            $payout = InvestmentPayout::query()->where('number', $match[0])->first();
        }

        if ($payout !== null) {
            $locked = $this->lock($payout);

            if (self::paymentRefusal($locked, $payment) === null) {
                $this->markPaid($locked, $payment, null);
            }
        }
    }

    /**
     * 1C cancelled (or unposted) the payment that paid a payout: back to approved, the agreement re-derived.
     */
    public function revertFromOneC(Payment $payment): void
    {
        $payout = InvestmentPayout::query()->where('payment_id', $payment->id)->lockForUpdate()->first();

        if ($payout === null || $payout->status !== InvestmentPayoutStatus::Paid) {
            return;
        }

        $payout->forceFill(['status' => InvestmentPayoutStatus::Approved, 'payment_id' => null, 'paid_amount' => null, 'paid_at' => null])->save();
        $payment->forceFill(['investment_agreement_id' => null])->save();
        $this->history->record($payout, InvestmentPayoutStatus::Paid, InvestmentPayoutStatus::Approved, null, null, StatusChangeSource::OneC, [
            'payment' => $payment->number, 'payment_cancelled_in_1c' => true,
        ]);
        $this->accounts->deriveClosed($payout->agreement->fresh());
    }

    public static function paymentRefusal(InvestmentPayout $payout, Payment $payment): ?string
    {
        return match (true) {
            $payout->status !== InvestmentPayoutStatus::Approved => __('investments.payouts.errors.not_approved'),
            $payment->direction !== PaymentDirection::Outgoing || $payment->status !== PaymentStatus::Confirmed => __('investments.payouts.errors.payment_not_outgoing'),
            $payment->company_id !== $payout->company_id => __('investments.contributions.refused.other_company'),
            strtoupper((string) $payment->currency) !== 'UZS' => __('investments.contributions.refused.foreign'),
            $payment->investment_agreement_id !== null || $payment->refund()->exists() || InvestmentPayout::query()->where('payment_id', $payment->id)->exists() => __('investments.payouts.errors.payment_used'),
            default => null,
        };
    }

    private function markPaid(InvestmentPayout $payout, Payment $payment, ?User $actor): void
    {
        $paid = DocumentTotals::wholeSum((float) $payment->amount);
        $payout->forceFill(['status' => InvestmentPayoutStatus::Paid, 'payment_id' => $payment->id, 'paid_amount' => $paid, 'paid_at' => $payment->paid_at ?? now()])->save();
        $payment->forceFill(['investment_agreement_id' => $payout->investment_agreement_id])->save();
        $this->history->record($payout, InvestmentPayoutStatus::Approved, InvestmentPayoutStatus::Paid, $actor, null, $actor === null ? StatusChangeSource::OneC : null, array_filter([
            'payment' => $payment->number, 'paid_amount' => $paid, 'short_by' => $paid < (float) $payout->net_amount ? DocumentTotals::wholeSum((float) $payout->net_amount - $paid) : null,
        ]));
        $this->history->event($payment, $payment->status, DocumentHistoryEvent::PaymentLinked, $actor, null, $actor === null ? StatusChangeSource::OneC : null, ['payout' => $payout->number]);
        $this->accounts->deriveClosed($payout->agreement->fresh());
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function authorizeApprove(InvestmentPayout $payout, User $actor): void
    {
        $response = Gate::forUser($actor)->inspect('approve', $payout);

        if ($response->denied() && Gate::forUser($actor)->allows('decide', $payout)) {
            throw new TransitionNotAllowed(__('investments.payouts.errors.own_request'));
        }

        $response->authorize();
    }

    private function lock(InvestmentPayout $payout): InvestmentPayout
    {
        $locked = InvestmentPayout::query()->whereKey($payout->id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('investments.errors.gone'));
        }

        return $locked;
    }
}
