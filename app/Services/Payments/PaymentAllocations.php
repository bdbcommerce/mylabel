<?php

namespace App\Services\Payments;

use App\Enums\AllocationSource;
use App\Enums\ClientInvoiceStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiCause;
use App\Enums\KpiTrigger;
use App\Enums\PaymentDirection;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\StatusChangeSource;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\RunOffDue;
use App\Services\Kpi\KpiDirty;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Applies 1C payments to client invoices (S11 review §2.1, §2.2, §3, E5, E6, E13): the only writer of
 * payment_allocations, client_invoices.paid_total / status from issue on, and payments.unallocated_amount.
 *  - allocate: finance / admin (payments.manage) or the import's auto-match; same company, invoices issued or partly
 *    paid, payment confirmed incoming UZS with a company; whole sums; Σ per payment ≤ its unallocated amount, per
 *    invoice ≤ its remaining amount.
 *  - remove: soft (row kept with who, when, why); the money goes back to credit.
 * Invoice status is derived: paid_total = Σ active allocations of confirmed payments → issued / partially_paid / paid,
 * one history row per change (actor = the allocator, or 1C). Locks: company → payment → invoices (id order).
 */
class PaymentAllocations
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * Whether the payment may take allocations at all (the reason when not).
     */
    public static function refusal(Payment $payment): ?string
    {
        return match (true) {
            $payment->direction !== PaymentDirection::Incoming => __('payments.allocate.refused.outgoing'),
            $payment->company_id === null => __('payments.allocate.refused.unknown'),
            $payment->status === PaymentStatus::Pending => __('payments.allocate.refused.pending'),
            $payment->status === PaymentStatus::Cancelled => __('payments.allocate.refused.cancelled'),
            strtoupper((string) $payment->currency) !== 'UZS' => __('payments.allocate.refused.foreign'),
            // S12b G9: a contribution, or held back as "Investor payment?" until finance decides.
            $payment->investment_agreement_id !== null => __('payments.allocate.refused.investment'),
            $payment->review_flag === PaymentReviewFlag::InvestorPayment => __('payments.allocate.refused.investor_payment'),
            default => null,
        };
    }

    /**
     * The confirm dialog's numbers for $amounts (invoice id => amount): each invoice's new paid amount and status, and
     * the signature the confirm is checked against.
     *
     * @param  array<string, int|float|string>  $amounts
     * @return array{rows: list<array{invoice: ClientInvoice, amount: float, paid: float, status: ClientInvoiceStatus}>, total: float, unallocated: float, signature: string}
     */
    public function preview(Payment $payment, array $amounts): array
    {
        $amounts = self::clean($amounts);
        $invoices = ClientInvoice::query()->whereKey(array_keys($amounts))->get()->keyBy('id');
        $rows = [];

        foreach ($amounts as $id => $amount) {
            $invoice = $invoices->get($id);

            if ($invoice === null) {
                continue;
            }

            $paid = (float) $invoice->paid_total + $amount;
            $rows[] = ['invoice' => $invoice, 'amount' => $amount, 'paid' => $paid, 'status' => self::statusFor($invoice, $paid)];
        }

        return [
            'rows' => $rows,
            'total' => (float) array_sum($amounts),
            'unallocated' => (float) $payment->unallocated_amount,
            'signature' => self::signature($payment, $invoices),
        ];
    }

    /**
     * Manual allocation (spec §3.6). $expectedSignature from the dialog: if the payment or an invoice changed meanwhile
     * nothing is written and PaymentChanged carries the fresh preview.
     *
     * @param  array<string, int|float|string>  $amounts  client_invoices.id => whole UZS
     *
     * @throws TransitionNotAllowed|PaymentChanged
     */
    public function allocate(Payment $payment, User $actor, array $amounts, ?string $expectedSignature = null): Payment
    {
        Gate::forUser($actor)->authorize('allocate', $payment);
        $amounts = self::clean($amounts);

        if ($amounts === []) {
            throw new TransitionNotAllowed(__('payments.allocate.errors.nothing'));
        }

        return DB::transaction(function () use ($payment, $actor, $amounts, $expectedSignature): Payment {
            [$locked, $invoices] = $this->lock($payment, array_keys($amounts));

            if ($expectedSignature !== null && ! hash_equals(self::signature($locked, $invoices), $expectedSignature)) {
                throw new PaymentChanged(__('payments.allocate.changed'), $this->preview($locked, $amounts));
            }

            $this->apply($locked, $invoices, $amounts, AllocationSource::Manual, $actor);

            return $locked;
        });
    }

    /**
     * Auto-match's allocation (inside the import's transaction, payment already locked by the caller's chain).
     *
     * @param  array<string, float>  $amounts
     */
    public function allocateAuto(Payment $payment, array $amounts): void
    {
        $amounts = self::clean($amounts);

        if ($amounts === []) {
            return;
        }

        [$locked, $invoices] = $this->lock($payment, array_keys($amounts));
        $this->apply($locked, $invoices, $amounts, AllocationSource::Auto, null);
        $payment->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * "Remove allocation…" (reason required) or a 1C change (actor null). The row is kept, struck through.
     *
     * @throws TransitionNotAllowed
     */
    public function remove(PaymentAllocation $allocation, ?User $actor, string $reason): void
    {
        if ($actor !== null) {
            Gate::forUser($actor)->authorize('allocate', $allocation->payment);
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('crm.confirm.reason_required'));
        }

        DB::transaction(function () use ($allocation, $actor, $reason): void {
            [$locked] = $this->lock($allocation->payment, [$allocation->allocatable_id]);
            $row = PaymentAllocation::query()->whereKey($allocation->id)->lockForUpdate()->first();

            if ($row === null || ! $row->isActive()) {
                throw new TransitionNotAllowed(__('payments.allocate.errors.already_removed'));
            }

            $this->removeLocked($locked, $row, $actor, mb_substr($reason, 0, 1000));
        });
    }

    /**
     * Remove allocations of an already locked payment (the importer on a 1C cancel / amount / payer change).
     *
     * @param  Collection<int, PaymentAllocation>  $allocations
     */
    public function removeForOneC(Payment $payment, Collection $allocations, string $reason): void
    {
        // S15a: which 1C change it was, for the KPI minus row (the importer passes one of these texts).
        $cause = match ($reason) {
            __('payments.removed.cancelled') => KpiCause::OneCCancelled,
            __('payments.removed.amount_changed') => KpiCause::OneCLowered,
            __('payments.removed.payer_changed') => KpiCause::PayerChanged,
            default => KpiCause::OneCCancelled,
        };

        foreach ($allocations as $allocation) {
            $this->removeLocked($payment, $allocation, null, $reason, $cause);
        }
    }

    /**
     * "Koʻrib chiqildi" (Q5): clears the review flag, logged with the actor.
     */
    public function markReviewed(Payment $payment, User $actor): Payment
    {
        Gate::forUser($actor)->authorize('allocate', $payment);

        return DB::transaction(function () use ($payment, $actor): Payment {
            // Company first (the lock order of allocations): "Not an investor payment" may allocate below.
            Company::withTrashed()->whereKey($payment->company_id)->lockForUpdate()->first();
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->review_flag === null || $locked->review_flag === PaymentReviewFlag::UnknownCompany) {
                throw new TransitionNotAllowed(__('payments.review.nothing'));
            }

            $flag = $locked->review_flag;
            $locked->forceFill(['review_flag' => null])->save();
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::Reviewed, $actor, null, null, ['flag' => $flag->value]);

            // S12b B13: "Not an investor payment" — auto-match runs once now, as for any payment (the import guard
            // held it back before matching). auto_matched_at is set again, so the guard never holds it a second time.
            if ($flag === PaymentReviewFlag::InvestorPayment && $locked->investment_agreement_id === null) {
                $locked->forceFill(['auto_matched_at' => null]);
                app(PaymentMatcher::class)->match($locked);

                if ($locked->auto_matched_at === null) {
                    $locked->forceFill(['auto_matched_at' => now()])->save();
                }
            }

            return $locked;
        });
    }

    /**
     * paid_total from the active allocations of confirmed payments, and the status that follows (whole sums).
     */
    /**
     * @param  array<string, mixed>  $meta
     * @param  array{cause?: ?KpiCause, text?: ?string, payment?: ?string}  $kpi  why money moved (S15a ledger row)
     */
    public function rederive(ClientInvoice $invoice, ?User $actor, array $meta = [], array $kpi = []): void
    {
        if (! in_array($invoice->status, [ClientInvoiceStatus::Issued, ClientInvoiceStatus::PartiallyPaid, ClientInvoiceStatus::Paid], true)) {
            return;
        }

        $paid = DocumentTotals::wholeSum((float) PaymentAllocation::query()->active()
            ->where('allocatable_type', $invoice->getMorphClass())->where('allocatable_id', $invoice->id)
            ->whereHas('payment', fn ($query) => $query->where('status', PaymentStatus::Confirmed))
            ->sum('amount'));
        $status = self::statusFor($invoice, $paid);
        $from = $invoice->status;
        $paidBefore = DocumentTotals::wholeSum((float) $invoice->paid_total);

        $invoice->forceFill(['paid_total' => $paid, 'status' => $status])->save();

        if ($from !== $status) {
            $this->history->record($invoice, $from, $status, $actor, null, $actor === null ? StatusChangeSource::OneC : null, $meta + ['paid_total' => $paid]);
        }

        // S15a (review §2.2 #1–#6, #16): the paid amount moved, so the order / ticket invoice may enter or leave the
        // KPI ledger; only marked here, evaluated after commit.
        if ($from !== $status || $paidBefore !== $paid) {
            app(KpiDirty::class)->invoice($invoice, $actor, KpiTrigger::Payment, $kpi['cause'] ?? null, $kpi['text'] ?? null, $kpi['payment'] ?? null);
        }

        // S12b §8.4: a funded sale in run-off may just have become paid, making the final settlement due now.
        if ($from !== $status && $status === ClientInvoiceStatus::Paid) {
            app(RunOffDue::class)->forInvoice($invoice);
        }
    }

    /**
     * What may still be allocated from $payment: its unallocated amount, but never more than the company's credit
     * (refunds hold part of it, review E6). Callers that write hold the company lock.
     */
    public static function available(Payment $payment): float
    {
        if ($payment->company_id === null) {
            return 0.0;
        }

        return max(0.0, min((float) $payment->unallocated_amount, CreditPosition::credit($payment->company_id)));
    }

    /**
     * Whole UZS from what was typed: digits with optional spaces as thousands separators. Empty = no amount; anything
     * else (a minus sign, letters, decimals) is null = invalid.
     */
    public static function parseAmount(mixed $amount): int|false|null
    {
        $text = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', (string) $amount);

        if ($text === '') {
            return null;
        }

        if (is_float($amount) && floor($amount) === $amount && $amount >= 0) {
            return (int) $amount;
        }

        return preg_match('/^\d+$/', (string) $text) ? (int) $text : false;
    }

    /**
     * amount − Σ active allocations.
     */
    public static function recountPayment(Payment $payment): void
    {
        $allocated = (float) $payment->allocations()->active()->sum('amount');
        $payment->forceFill(['unallocated_amount' => DocumentTotals::wholeSum(max(0, (float) $payment->amount - $allocated))])->save();
    }

    public static function statusFor(ClientInvoice $invoice, float $paid): ClientInvoiceStatus
    {
        if ($invoice->status === ClientInvoiceStatus::Paid && DocumentTotals::wholeSum((float) $invoice->total) === 0.0) {
            return ClientInvoiceStatus::Paid;
        }

        return match (true) {
            $paid <= 0 => ClientInvoiceStatus::Issued,
            $paid >= (float) $invoice->total => ClientInvoiceStatus::Paid,
            default => ClientInvoiceStatus::PartiallyPaid,
        };
    }

    /**
     * @param  Collection<string, ClientInvoice>  $invoices
     * @param  array<string, float>  $amounts
     */
    private function apply(Payment $payment, Collection $invoices, array $amounts, AllocationSource $source, ?User $actor): void
    {
        if (($refusal = self::refusal($payment)) !== null) {
            throw new TransitionNotAllowed($refusal);
        }

        // E6: money a refund holds is not this payment's to give again. The company's credit is recomputed here, under
        // the company lock taken in lock(), so the cap is min(this payment's unallocated amount, the company's credit).
        $available = self::available($payment);

        if (array_sum($amounts) > $available) {
            throw new TransitionNotAllowed(__('payments.allocate.errors.over_payment', ['amount' => OfferDocument::money($available)]));
        }

        foreach ($amounts as $id => $amount) {
            $invoice = $invoices->get($id);

            if ($invoice === null || $invoice->company_id !== $payment->company_id) {
                throw new TransitionNotAllowed(__('payments.allocate.errors.other_company'));
            }

            if (! in_array($invoice->status, ClientInvoice::OPEN_STATUSES, true)) {
                throw new TransitionNotAllowed(__('payments.allocate.errors.not_open', ['number' => $invoice->number]));
            }

            if ($amount > $invoice->remaining()) {
                throw new TransitionNotAllowed(__('payments.allocate.errors.over_invoice', ['number' => $invoice->number, 'amount' => OfferDocument::money($invoice->remaining())]));
            }
        }

        foreach ($amounts as $id => $amount) {
            $invoice = $invoices->get($id);
            $payment->allocations()->create([
                'allocatable_type' => $invoice->getMorphClass(),
                'allocatable_id' => $invoice->id,
                'amount' => $amount,
                'source' => $source,
                'created_by' => $actor?->id,
            ]);
            $this->history->event($payment, $payment->status, DocumentHistoryEvent::Allocated, $actor, null, $actor === null ? StatusChangeSource::OneC : null, [
                'invoice' => $invoice->number, 'amount' => $amount, 'source' => $source->value,
            ]);
            $this->rederive($invoice, $actor, ['payment' => $payment->number, 'amount' => $amount, 'source' => $source->value], ['payment' => (string) $payment->id]);
        }

        self::recountPayment($payment);
    }

    private function removeLocked(Payment $payment, PaymentAllocation $allocation, ?User $actor, string $reason, ?KpiCause $cause = null): void
    {
        $allocation->forceFill(['removed_at' => now(), 'removed_by' => $actor?->id, 'removed_reason' => $reason])->save();

        // S13: an outgoing payment's allocation to a supplier invoice; that invoice's paid status is re-derived there.
        if ($allocation->allocatable_type === (new SupplierInvoice)->getMorphClass()) {
            $this->removeSupplierLocked($payment, $allocation, $actor, $reason);

            return;
        }

        $invoice = ClientInvoice::query()->whereKey($allocation->allocatable_id)->lockForUpdate()->first();

        $this->history->event($payment, $payment->status, DocumentHistoryEvent::AllocationRemoved, $actor, $reason, $actor === null ? StatusChangeSource::OneC : null, [
            'invoice' => $invoice?->number, 'amount' => (float) $allocation->amount,
        ]);

        if ($invoice !== null) {
            $before = $invoice->status;
            $this->rederive($invoice, $actor, ['payment' => $payment->number, 'removed' => (float) $allocation->amount], [
                'cause' => $cause ?? KpiCause::AllocationRemoved,
                'text' => $cause === null ? $reason : null,
                'payment' => (string) $payment->id,
            ]);

            if ($before === $invoice->status) {
                $this->history->event($invoice, $invoice->status, DocumentHistoryEvent::AllocationRemoved, $actor, $reason, $actor === null ? StatusChangeSource::OneC : null, ['payment' => $payment->number, 'amount' => (float) $allocation->amount]);
            }
        }

        self::recountPayment($payment);
    }

    private function removeSupplierLocked(Payment $payment, PaymentAllocation $allocation, ?User $actor, string $reason): void
    {
        $invoice = SupplierInvoice::query()->whereKey($allocation->allocatable_id)->lockForUpdate()->first();
        $source = $actor === null ? StatusChangeSource::OneC : null;

        $this->history->event($payment, $payment->status, DocumentHistoryEvent::AllocationRemoved, $actor, $reason, $source, [
            'invoice' => $invoice?->number, 'amount' => (float) $allocation->amount,
        ]);

        if ($invoice !== null) {
            $before = $invoice->status;
            app(SupplierInvoicePayments::class)->rederive($invoice, $actor, ['payment' => $payment->number, 'removed' => (float) $allocation->amount]);

            if ($before === $invoice->status) {
                $this->history->event($invoice, $invoice->status, DocumentHistoryEvent::AllocationRemoved, $actor, $reason, $source, ['payment' => $payment->number, 'amount' => (float) $allocation->amount]);
            }
        }

        self::recountPayment($payment);
    }

    /**
     * Lock company → payment → invoices (id order).
     *
     * @param  list<string>  $invoiceIds
     * @return array{0: Payment, 1: Collection<string, ClientInvoice>}
     */
    private function lock(Payment $payment, array $invoiceIds): array
    {
        if ($payment->company_id !== null) {
            Company::withTrashed()->whereKey($payment->company_id)->lockForUpdate()->first();
        }

        $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('payments.errors.gone'));
        }

        $invoices = ClientInvoice::query()->whereKey($invoiceIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [$locked, $invoices];
    }

    /**
     * @param  Collection<string, ClientInvoice>  $invoices
     */
    private static function signature(Payment $payment, Collection $invoices): string
    {
        return md5((float) $payment->unallocated_amount.'|'.$payment->status->value.'|'.$invoices->sortKeys()
            ->map(fn (ClientInvoice $invoice): string => $invoice->id.':'.(float) $invoice->paid_total.':'.$invoice->status->value)->implode(','));
    }

    /**
     * Whole positive sums only, keyed by invoice id; empty and 0 rows are skipped, anything else invalid is refused.
     *
     * @param  array<string, int|float|string|null>  $amounts
     * @return array<string, float>
     *
     * @throws TransitionNotAllowed
     */
    private static function clean(array $amounts): array
    {
        $clean = [];

        foreach ($amounts as $id => $amount) {
            $value = self::parseAmount($amount);

            if ($value === false) {
                throw new TransitionNotAllowed(__('payments.allocate.errors.invalid'));
            }

            if ($value !== null && $value > 0) {
                $clean[(string) $id] = (float) $value;
            }
        }

        return $clean;
    }
}
