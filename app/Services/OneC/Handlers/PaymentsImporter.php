<?php

namespace App\Services\OneC\Handlers;

use App\Enums\DocumentHistoryEvent;
use App\Enums\PaymentDirection;
use App\Enums\PaymentMethod;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\StatusChangeSource;
use App\Enums\SyncState;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\StatusRecorder;
use App\Services\Investments\InvestmentContributions;
use App\Services\Investments\InvestmentPayoutWorkflow;
use App\Services\OneC\OneCClient;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;
use App\Services\Payments\CreditPosition;
use App\Services\Payments\PaymentAllocations;
use App\Services\Payments\PaymentMatcher;
use App\Services\Payments\RefundWorkflow;
use App\Services\Payments\SupplierInvoicePayments;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Payments from 1C (S11 review §2.2, §6 §9, D6, E3, E7, E8), matched by external_1c_id; 1C is the only source.
 *  - status: posted → confirmed; unposted → pending (cancelled once it had been confirmed); deleted → cancelled. A
 *    record without a status is posted.
 *  - payer: 1C company id, else the payer STIR; unknown → stored with no company, flagged "Unknown payer" and looked
 *    up again on every run (D6).
 *  - changes on an existing payment are never silently overwritten: a cancel removes every allocation; an amount
 *    lowered below what is allocated removes allocations newest first until it fits; a payer change removes them all
 *    and moves the payment. Each raises a review flag, writes history and re-derives the invoices; negative company
 *    credit is flagged too.
 *  - incoming confirmed UZS payments of a known payer are auto-matched once (PaymentMatcher); foreign currency is
 *    flagged, never matched, not credit (E8).
 *  - outgoing payments referencing a refund request (basis id = the refund's 1C id, or its RFD number in the purpose)
 *    close that refund (RefundWorkflow::markPaid); then an investment payout; then a supplier invoice by a sure key
 *    (SupplierInvoicePayments, S13); others are "unlinked outgoing" and never touch credit.
 *  - investment money (S12b G9): an incoming payment that would be auto-matched but whose payer has a draft / active
 *    investment agreement, or whose purpose names IA-…, is not matched and is flagged "Investor payment?" (not
 *    credit until finance links it as a contribution or marks it reviewed). A payment linked as a contribution
 *    keeps it in step: cancelled → contribution cancelled, amount → follows (lowered = flagged), payer → unlinked.
 */
class PaymentsImporter extends InboundImporter
{
    public function __construct(
        OneCClient $client,
        private StatusRecorder $statusRecorder,
        private PaymentAllocations $allocations,
        private PaymentMatcher $matcher,
        private RefundWorkflow $refunds,
        private InvestmentContributions $contributions,
        private InvestmentPayoutWorkflow $payouts,
        private SupplierInvoicePayments $supplierInvoices,
    ) {
        parent::__construct($client);
    }

    protected function fieldNames(): array
    {
        return [
            'external_1c_id', 'external_1c_number', 'status', 'company_external_id', 'payer_tax_id', 'payer_name', 'direction',
            'amount', 'currency', 'exchange_rate', 'paid_at', 'document_date', 'reference', 'purpose', 'basis_external_id',
        ];
    }

    /**
     * After the run: every payment still without a company is looked up again by its STIR (D6), even when 1C sent
     * nothing new about it.
     */
    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = parent::run($endpoint, $cursor, $subjectId);

        DB::transaction(function (): void {
            Payment::query()->whereNull('company_id')->whereNotNull('payer_tax_id')->lockForUpdate()->get()
                ->each(fn (Payment $payment) => $this->resolvePayer($payment));
        });

        return $result;
    }

    protected function import(array $record): string
    {
        $externalId = $this->required($record, 'external_1c_id');

        if (! is_numeric($record['amount'] ?? null)) {
            throw new OneCException(__('crm.sync.errors.missing_field', ['field' => 'amount']));
        }

        $payment = Payment::withTrashed()->where('external_1c_id', $externalId)->lockForUpdate()->first();
        $isNew = $payment === null;
        $paidAt = filled($record['paid_at'] ?? null) ? Carbon::parse((string) $record['paid_at'], (string) config('one_c.timezone')) : ($payment?->paid_at ?? now());
        $companyId = $this->companyFor($record);
        $amount = DocumentTotals::wholeSum((float) $record['amount']);
        $status = self::status($record['status'] ?? null, $payment?->status);
        $direction = PaymentDirection::tryFrom((string) ($record['direction'] ?? '')) ?? $payment?->direction ?? PaymentDirection::Incoming;
        $currency = strtoupper((string) ($record['currency'] ?? $payment?->currency ?? 'UZS'));

        $payment ??= new Payment([
            'number' => DocumentSequence::next('payment', $paidAt),
            'method' => PaymentMethod::Bank,
            'status' => $status,
            'amount' => $amount,
            'company_id' => $companyId,
        ]);

        $before = $isNew ? null : ['status' => $payment->status, 'amount' => (float) $payment->amount, 'company_id' => $payment->company_id];

        $payment->fill([
            'external_1c_id' => $externalId,
            'external_1c_number' => $record['external_1c_number'] ?? $payment->external_1c_number,
            'payer_tax_id' => filled($record['payer_tax_id'] ?? null) ? preg_replace('/\D/', '', (string) $record['payer_tax_id']) : $payment->payer_tax_id,
            'payer_name' => $record['payer_name'] ?? $payment->payer_name,
            'direction' => $direction,
            'currency' => $currency,
            'exchange_rate' => is_numeric($record['exchange_rate'] ?? null) ? (float) $record['exchange_rate'] : ($payment->exchange_rate ?? 1),
            'paid_at' => $paidAt,
            'document_date' => filled($record['document_date'] ?? null) ? Carbon::parse((string) $record['document_date'])->toDateString() : ($payment->document_date ?? $paidAt->toDateString()),
            'reference' => $record['reference'] ?? $payment->reference,
            'purpose' => $record['purpose'] ?? $payment->purpose,
            'basis_external_id' => $record['basis_external_id'] ?? $payment->basis_external_id,
            'sync_state' => SyncState::Synced,
        ]);

        if (! $isNew && ! $payment->isDirty() && $before['status'] === $status && $before['amount'] === $amount && $before['company_id'] === $companyId) {
            return 'skipped';
        }

        $payment->synced_at = now();

        if ($isNew) {
            $payment->forceFill([
                'manager_id' => $companyId === null ? null : Company::withTrashed()->whereKey($companyId)->value('manager_id'),
                'unallocated_amount' => $amount,
                'payer_checked_at' => $companyId === null ? now() : null,
                'review_flag' => match (true) {
                    $companyId === null && $direction === PaymentDirection::Incoming => PaymentReviewFlag::UnknownCompany,
                    $currency !== 'UZS' && $direction === PaymentDirection::Incoming => PaymentReviewFlag::ForeignCurrency,
                    default => null,
                },
            ])->save();
            $this->statusRecorder->record($payment, null, $status, null, null, StatusChangeSource::OneC);
        } else {
            $payment->save();
            $this->applyChanges($payment, $before, $status, $amount, $companyId, filled($record['company_external_id'] ?? null) || filled($record['payer_tax_id'] ?? null));
        }

        $this->afterImport($payment);

        return $isNew ? 'created' : 'updated';
    }

    /**
     * @param  array{status: PaymentStatus, amount: float, company_id: ?int}  $before
     */
    private function applyChanges(Payment $payment, array $before, PaymentStatus $status, float $amount, ?int $companyId, bool $payerNamed): void
    {
        $active = fn () => $payment->allocations()->active()->latest('id')->get();

        // Payer changed in 1C: never keep an allocation across companies (review §2.2). A new payer the CRM doesn't
        // know yet leaves the payment with no company (D6: the payer STIR is kept and looked up again every run).
        if ($before['company_id'] !== null && $companyId !== $before['company_id'] && ($companyId !== null || $payerNamed)) {
            $this->allocations->removeForOneC($payment, $active(), __('payments.removed.payer_changed'));
            $payment->forceFill([
                'company_id' => $companyId,
                'manager_id' => $companyId === null ? null : Company::withTrashed()->whereKey($companyId)->value('manager_id'),
                'payer_checked_at' => $companyId === null ? now() : $payment->payer_checked_at,
            ])->save();
            PaymentAllocations::recountPayment($payment);
            $this->flag($payment, PaymentReviewFlag::PayerChanged, ['old' => $before['company_id'], 'new' => $companyId, 'payer_tax_id' => $payment->payer_tax_id]);
        } elseif ($companyId !== null && $before['company_id'] === null) {
            $this->setPayer($payment, $companyId);
        }

        if ($status !== $before['status']) {
            $payment->forceFill(['status' => $status])->save();
            $this->statusRecorder->record($payment, $before['status'], $status, null, null, StatusChangeSource::OneC);

            if ($before['status'] === PaymentStatus::Confirmed) {
                $removed = $active();
                $this->allocations->removeForOneC($payment, $removed, __('payments.removed.cancelled'));

                // User, 2026-11-14: an outgoing payment that had paid a refund puts the refund back (requested, or
                // cancelled if it had been cancelled before 1C paid it); credit follows.
                $refund = $payment->direction === PaymentDirection::Outgoing ? Refund::query()->where('payment_id', $payment->id)->first() : null;

                if ($refund !== null) {
                    $this->refunds->revertPaid($refund, $payment);
                }

                // S12b: an outgoing payment that paid an investment payout puts it back to approved.
                if ($payment->direction === PaymentDirection::Outgoing) {
                    $this->payouts->revertFromOneC($payment);
                }

                if ($removed->isNotEmpty() || $refund !== null || $payment->direction === PaymentDirection::Incoming) {
                    $this->flag($payment, PaymentReviewFlag::CancelledInOneC, array_filter(['removed' => $removed->count(), 'refund' => $refund?->number]));
                }
            }
        }

        if ($amount !== $before['amount']) {
            $payment->forceFill(['amount' => $amount])->save();
            $allocated = (float) $payment->allocations()->active()->sum('amount');
            $remove = collect();

            // Newest first until what stays allocated fits the new amount.
            foreach ($active() as $allocation) {
                if ($allocated <= $amount) {
                    break;
                }

                $remove->push($allocation);
                $allocated -= (float) $allocation->amount;
            }

            $this->allocations->removeForOneC($payment, $remove, __('payments.removed.amount_changed'));
            PaymentAllocations::recountPayment($payment);

            if ($remove->isNotEmpty() || ($payment->investment_agreement_id !== null && $amount < $before['amount'])) {
                $this->flag($payment, PaymentReviewFlag::AmountChanged, ['old' => $before['amount'], 'new' => $amount]);
            } else {
                $this->statusRecorder->event($payment, $payment->status, DocumentHistoryEvent::ChangedInOneC, null, null, StatusChangeSource::OneC, ['amount' => ['old' => $before['amount'], 'new' => $amount]]);
            }
        }

        // S12b G9: a contribution follows its payment (cancel, amount, payer); logged on the agreement.
        $this->contributions->syncFromOneC($payment, $before);

        PaymentAllocations::recountPayment($payment);
    }

    /**
     * Auto-match, refund link and the negative-credit check, after any import of the payment.
     */
    private function afterImport(Payment $payment): void
    {
        if ($payment->direction === PaymentDirection::Outgoing) {
            if ($payment->status === PaymentStatus::Confirmed && ($refund = $this->refundFor($payment)) !== null) {
                $this->refunds->markPaid($refund, $payment);
            } else {
                // S12b: an IPY number in the purpose (or the payout as basis) pays that approved payout.
                $this->payouts->matchFromOneC($payment);

                // S13 review §7: then a sure key to an approved supplier invoice of the payee; else unlinked outgoing.
                if ($payment->status === PaymentStatus::Confirmed) {
                    $this->supplierInvoices->match($payment);
                }
            }

            return;
        }

        // S12b G9: hold back what looks like investor money before it can pay invoices or become credit. Auto-match
        // counts as done, so once finance marks it reviewed the payment stays for manual allocation.
        if (PaymentMatcher::eligible($payment) && $payment->review_flag === null && InvestmentContributions::looksLikeInvestment($payment)) {
            $payment->forceFill(['auto_matched_at' => now()])->save();
            $this->flag($payment, PaymentReviewFlag::InvestorPayment, []);

            return;
        }

        $this->matcher->match($payment);

        if ($payment->company_id !== null && $payment->review_flag === null && CreditPosition::credit($payment->company_id) < 0) {
            $this->flag($payment, PaymentReviewFlag::NegativeCredit, []);
        }
    }

    private function resolvePayer(Payment $payment): void
    {
        $companyId = $this->companyFor(['payer_tax_id' => $payment->payer_tax_id]);
        $payment->forceFill(['payer_checked_at' => now()])->save();

        if ($companyId !== null) {
            $this->setPayer($payment, $companyId);
            $this->afterImport($payment);
        }
    }

    private function setPayer(Payment $payment, int $companyId): void
    {
        $payment->forceFill([
            'company_id' => $companyId,
            'manager_id' => Company::withTrashed()->whereKey($companyId)->value('manager_id'),
            'review_flag' => $payment->review_flag === PaymentReviewFlag::UnknownCompany ? null : $payment->review_flag,
        ])->save();
        $this->statusRecorder->event($payment, $payment->status, DocumentHistoryEvent::PayerResolved, null, null, StatusChangeSource::OneC, ['company' => $companyId]);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function flag(Payment $payment, PaymentReviewFlag $flag, array $meta): void
    {
        $payment->forceFill(['review_flag' => $flag])->save();
        $this->statusRecorder->event($payment, $payment->status, DocumentHistoryEvent::ChangedInOneC, null, null, StatusChangeSource::OneC, ['flag' => $flag->value] + $meta);
    }

    /**
     * The client by 1C id, else by the payer's STIR (an approved company first, the oldest if several).
     *
     * @param  array<string, mixed>  $record
     */
    private function companyFor(array $record): ?int
    {
        if (filled($record['company_external_id'] ?? null)) {
            $id = Company::withTrashed()->where('external_1c_id', (string) $record['company_external_id'])->value('id');

            if ($id !== null) {
                return (int) $id;
            }
        }

        $taxId = preg_replace('/\D/', '', (string) ($record['payer_tax_id'] ?? ''));

        if ($taxId === '') {
            return null;
        }

        $id = Company::withTrashed()->where('tax_id', $taxId)->orderByRaw("case when registration_status = 'approved' then 0 else 1 end")->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    private function refundFor(Payment $payment): ?Refund
    {
        if (filled($payment->basis_external_id)) {
            $refund = Refund::query()->where('external_1c_id', $payment->basis_external_id)->first();

            if ($refund !== null) {
                return $refund;
            }
        }

        if (preg_match('/\bRFD-\d{4}-\d{6}\b/u', mb_strtoupper((string) $payment->purpose), $match)) {
            return Refund::query()->where('number', $match[0])->first();
        }

        return null;
    }

    private static function status(mixed $value, ?PaymentStatus $current): PaymentStatus
    {
        return match (strtolower(trim((string) $value))) {
            '', 'posted', 'confirmed', 'проведен', 'проведён' => PaymentStatus::Confirmed,
            'deleted', 'cancelled', 'canceled', 'удален', 'удалён' => PaymentStatus::Cancelled,
            'unposted', 'pending', 'не проведен', 'не проведён' => $current === PaymentStatus::Confirmed || $current === PaymentStatus::Cancelled ? PaymentStatus::Cancelled : PaymentStatus::Pending,
            default => throw new OneCException(__('payments.errors.unknown_status', ['status' => (string) $value])),
        };
    }
}
