<?php

namespace App\Services\Payments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\PaymentReviewFlag;
use App\Enums\RefundReason;
use App\Enums\RefundStatus;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\DocumentSequence;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\RefundSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Money back to a client (S11 review §2.3, D5, E6; spec §3.8/§3.9), the only writer of refunds.status:
 *  - create (refunds.manage): amount whole UZS ≤ the company's credit, recomputed under the company lock (so a
 *    concurrent allocation or refund is seen); reason from the fixed list, text required for "other"; one of the
 *    company's bank accounts, snapshotted; refused when the same user added / changed that account in the last
 *    30 days (D5). Held off the credit at once and queued to 1C as a refund request.
 *  - cancel (requested only, reason required): the amount returns to credit; never sent to 1C (manual cancel).
 *  - paid: when 1C's outgoing payment referencing it is imported (paid_amount may differ; a cancelled refund paid
 *    anyway goes back to paid with a warning).
 */
class RefundWorkflow
{
    public const D5_DAYS = 30;

    public function __construct(private StatusRecorder $history, private RefundSync $oneC) {}

    /**
     * Whether $actor may refund to this account now (D5); the refusal text when not.
     */
    public static function accountRefusal(CompanyBankAccount $account, User $actor): ?string
    {
        if ($account->changed_by === $actor->id && $account->changed_at !== null && $account->changed_at->gt(now()->subDays(self::D5_DAYS))) {
            return __('refunds.errors.d5', ['date' => $account->changed_at->translatedFormat('j M')]);
        }

        return null;
    }

    /**
     * @param  array{amount?: mixed, reason_code?: ?string, reason_text?: ?string, bank_account_id?: mixed, expected_credit?: mixed}  $input
     *
     * @throws TransitionNotAllowed|RefundCreditChanged
     */
    public function create(Company $company, User $actor, array $input): Refund
    {
        Gate::forUser($actor)->authorize('create', [Refund::class, $company]);

        $amount = (int) preg_replace('/\D/', '', (string) ($input['amount'] ?? ''));
        $reason = RefundReason::tryFrom((string) ($input['reason_code'] ?? ''));
        $text = filled($input['reason_text'] ?? null) ? mb_substr(trim((string) $input['reason_text']), 0, 1000) : null;

        if ($amount <= 0) {
            throw new TransitionNotAllowed(__('refunds.errors.amount_required'));
        }

        if ($reason === null) {
            throw new TransitionNotAllowed(__('refunds.errors.reason_required'));
        }

        if ($reason === RefundReason::Other && $text === null) {
            throw new TransitionNotAllowed(__('refunds.errors.text_required'));
        }

        return DB::transaction(function () use ($company, $actor, $input, $amount, $reason, $text): Refund {
            $locked = Company::withTrashed()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $credit = CreditPosition::credit($locked->id);

            if ($amount > $credit) {
                $expected = $input['expected_credit'] ?? null;

                if ($expected !== null && (float) $expected !== $credit) {
                    throw new RefundCreditChanged(__('refunds.errors.credit_changed', ['amount' => OfferDocument::money(max(0, $credit))]), $credit);
                }

                throw new TransitionNotAllowed(__('refunds.errors.over_credit', ['amount' => OfferDocument::money(max(0, $credit))]));
            }

            $account = CompanyBankAccount::query()->where('company_id', $locked->id)->whereKey((int) ($input['bank_account_id'] ?? 0))->first();

            if ($account === null) {
                throw new TransitionNotAllowed(__('refunds.errors.account_required'));
            }

            if (($refusal = self::accountRefusal($account, $actor)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            $refund = Refund::query()->create([
                'number' => DocumentSequence::next('refund'),
                'status' => RefundStatus::Requested,
                'company_id' => $locked->id,
                'manager_id' => $locked->manager_id,
                'created_by' => $actor->id,
                'amount' => $amount,
                'currency' => 'UZS',
                'reason_code' => $reason,
                'reason_text' => $text,
                'company_bank_account_id' => $account->id,
                'bank_account_snapshot' => self::snapshot($account, $locked),
            ]);

            $this->history->record($refund, null, RefundStatus::Requested, $actor, $text ?? $reason->label(), null, ['credit_before' => $credit]);
            $this->oneC->markRequested($refund);

            return $refund;
        });
    }

    /**
     * @throws TransitionNotAllowed
     */
    public function cancel(Refund $refund, User $actor, string $reason): Refund
    {
        Gate::forUser($actor)->authorize('cancel', $refund);
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('crm.confirm.reason_required'));
        }

        return DB::transaction(function () use ($refund, $actor, $reason): Refund {
            Company::withTrashed()->whereKey($refund->company_id)->lockForUpdate()->first();
            $locked = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RefundStatus::Requested) {
                throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
            }

            $locked->forceFill([
                'status' => RefundStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                // Never sent: a request still waiting is dropped; one 1C has stays synced (cancel it in 1C by hand).
                'sync_state' => filled($locked->external_1c_id) ? $locked->sync_state : null,
                'sync_next_attempt_at' => filled($locked->external_1c_id) ? $locked->sync_next_attempt_at : null,
            ])->save();

            $this->history->record($locked, RefundStatus::Requested, RefundStatus::Cancelled, $actor, mb_substr($reason, 0, 1000), null, array_filter([
                'cancel_in_1c' => filled($locked->external_1c_id) ?: null,
            ]));

            return $locked;
        });
    }

    /**
     * 1C imported the outgoing payment that pays $refund (inside the importer's transaction). Paid less: the difference
     * returns to credit; more: credit may go negative (flagged). A cancelled refund paid anyway is set back to paid
     * with a warning history row.
     */
    public function markPaid(Refund $refund, Payment $payment): void
    {
        Company::withTrashed()->whereKey($refund->company_id)->lockForUpdate()->first();
        $locked = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

        if ($locked->status === RefundStatus::Paid && $locked->payment_id === $payment->id && (float) $locked->paid_amount === (float) $payment->amount) {
            return;
        }

        $from = $locked->status;
        $paidAmount = DocumentTotals::wholeSum((float) $payment->amount);

        $locked->forceFill([
            'status' => RefundStatus::Paid,
            'payment_id' => $payment->id,
            'paid_amount' => $paidAmount,
            'paid_at' => $payment->paid_at ?? now(),
        ])->save();

        if ($from !== RefundStatus::Paid) {
            $this->history->record($locked, $from, RefundStatus::Paid, null, null, StatusChangeSource::OneC, array_filter([
                'payment' => $payment->number,
                'paid_amount' => $paidAmount,
                'requested' => (float) $locked->amount,
                'paid_after_cancel' => $from === RefundStatus::Cancelled ?: null,
            ], fn (mixed $value): bool => $value !== null));
        }

        if (CreditPosition::credit($locked->company_id) < 0 && $payment->review_flag === null) {
            $payment->forceFill(['review_flag' => PaymentReviewFlag::NegativeCredit])->save();
            $this->history->event($payment, $payment->status, DocumentHistoryEvent::ChangedInOneC, null, null, StatusChangeSource::OneC, ['flag' => PaymentReviewFlag::NegativeCredit->value]);
        }
    }

    /**
     * 1C cancelled the outgoing payment that had paid $refund (user, 2026-11-14), inside the importer's transaction:
     * the refund goes back to requested (its amount is held off the credit again), or back to cancelled when it had
     * been cancelled before 1C paid it (the paid-after-cancel case in reverse, amount back to credit). History on the
     * refund; the importer flags the payment.
     */
    public function revertPaid(Refund $refund, Payment $payment): void
    {
        Company::withTrashed()->whereKey($refund->company_id)->lockForUpdate()->first();
        $locked = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== RefundStatus::Paid || $locked->payment_id !== $payment->id) {
            return;
        }

        $wasCancelled = $locked->cancelled_at !== null;
        $to = $wasCancelled ? RefundStatus::Cancelled : RefundStatus::Requested;

        $locked->forceFill(['status' => $to, 'payment_id' => null, 'paid_amount' => null, 'paid_at' => null])->save();
        $this->history->record($locked, RefundStatus::Paid, $to, null, null, StatusChangeSource::OneC, [
            'payment' => $payment->number,
            'payment_cancelled_in_1c' => true,
        ]);
    }

    /**
     * @return array{bank_name: ?string, mfo: ?string, swift: ?string, account_number: ?string, holder: ?string, currency: ?string}
     */
    public static function snapshot(CompanyBankAccount $account, Company $company): array
    {
        return [
            'bank_name' => $account->bank_name,
            'mfo' => $account->mfo,
            'swift' => $account->swift,
            'account_number' => $account->account_number,
            'holder' => $company->legal_name,
            'currency' => $account->currency,
        ];
    }
}
