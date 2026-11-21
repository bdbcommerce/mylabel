<?php

namespace App\Services\Payments;

use App\Enums\AllocationSource;
use App\Enums\DocumentHistoryEvent;
use App\Enums\PaymentDirection;
use App\Enums\PaymentStatus;
use App\Enums\StatusChangeSource;
use App\Enums\SupplierInvoiceStatus;
use App\Models\Company;
use App\Models\InvestmentPayout;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Refund;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Outgoing 1C payments to suppliers → supplier invoices (S13 review §7). The only writer of supplier_invoices.paid_total
 * and of the paid statuses (approved → partially_paid → paid, derived from active allocations of confirmed payments).
 *
 *  - auto-match (once per payment, auto_matched_at): only sure keys, within the payment's company: the 1C basis
 *    document = the invoice's 1C id, our SINV- number in the purpose, or the supplier's own invoice number as a token
 *    of the purpose when exactly one approved invoice of that company has it. Approved / part-paid invoices only,
 *    capped at what remains; no oldest-first fallback; the rest stays unallocated (supplier advance).
 *  - manual: finance / admin (payments.manage) to approved invoices of the same company.
 *  - removal goes through PaymentAllocations (row kept; a 1C cancel / lower amount / payee change), which calls rederive().
 * Never for a payment that pays a refund or an investment payout. Locks: company → payment → invoices (id order).
 */
class SupplierInvoicePayments
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * Why $payment can't pay supplier invoices, or null.
     */
    public static function refusal(Payment $payment): ?string
    {
        return match (true) {
            $payment->direction !== PaymentDirection::Outgoing => __('supplier_invoices.payments.refused.incoming'),
            $payment->company_id === null => __('payments.allocate.refused.unknown'),
            $payment->status === PaymentStatus::Pending => __('payments.allocate.refused.pending'),
            $payment->status === PaymentStatus::Cancelled => __('payments.allocate.refused.cancelled'),
            strtoupper((string) $payment->currency) !== 'UZS' => __('payments.allocate.refused.foreign'),
            $payment->investment_agreement_id !== null => __('payments.allocate.refused.investment'),
            self::paysSomethingElse($payment) => __('supplier_invoices.payments.refused.linked'),
            default => null,
        };
    }

    /**
     * The import's auto-match of a confirmed outgoing payment (inside its transaction).
     */
    public function match(Payment $payment): void
    {
        if ($payment->auto_matched_at !== null || self::refusal($payment) !== null) {
            return;
        }

        $payment->forceFill(['auto_matched_at' => now()])->save();
        $left = (float) $payment->unallocated_amount;
        $amounts = [];

        foreach ($this->targets($payment) as $invoice) {
            if ($left <= 0) {
                break;
            }

            $amount = min($left, $invoice->remaining());

            if ($amount > 0) {
                $amounts[$invoice->id] = $amount;
                $left -= $amount;
            }
        }

        if ($amounts === []) {
            return;
        }

        [$locked, $invoices] = $this->lock($payment, array_keys($amounts));
        $this->apply($locked, $invoices, $amounts, AllocationSource::Auto, null);
        $payment->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Manual allocation by finance / admin.
     *
     * @param  array<string, int|float|string>  $amounts  supplier_invoices.id => whole UZS
     *
     * @throws TransitionNotAllowed
     */
    public function allocate(Payment $payment, User $actor, array $amounts): Payment
    {
        Gate::forUser($actor)->authorize('allocate', $payment);
        $clean = [];

        foreach ($amounts as $id => $amount) {
            $value = PaymentAllocations::parseAmount($amount);

            if ($value === false) {
                throw new TransitionNotAllowed(__('payments.allocate.errors.invalid'));
            }

            if ($value !== null && $value > 0) {
                $clean[(string) $id] = (float) $value;
            }
        }

        if ($clean === []) {
            throw new TransitionNotAllowed(__('payments.allocate.errors.nothing'));
        }

        return DB::transaction(function () use ($payment, $actor, $clean): Payment {
            [$locked, $invoices] = $this->lock($payment, array_keys($clean));
            $this->apply($locked, $invoices, $clean, AllocationSource::Manual, $actor);

            return $locked;
        });
    }

    /**
     * paid_total from the active allocations of confirmed payments, and the status that follows (whole sums). Only for
     * approved and later; a status change gets a history row (actor = allocator, or 1C).
     *
     * @param  array<string, mixed>  $meta
     */
    public function rederive(SupplierInvoice $invoice, ?User $actor, array $meta = []): void
    {
        if (! in_array($invoice->status, [SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::PartiallyPaid, SupplierInvoiceStatus::Paid], true)) {
            return;
        }

        $paid = DocumentTotals::wholeSum((float) PaymentAllocation::query()->active()
            ->where('allocatable_type', $invoice->getMorphClass())->where('allocatable_id', $invoice->id)
            ->whereHas('payment', fn ($query) => $query->where('status', PaymentStatus::Confirmed))
            ->sum('amount'));
        $status = match (true) {
            $paid <= 0 => SupplierInvoiceStatus::Approved,
            $paid >= (float) $invoice->total => SupplierInvoiceStatus::Paid,
            default => SupplierInvoiceStatus::PartiallyPaid,
        };
        $from = $invoice->status;

        $invoice->forceFill(['paid_total' => $paid, 'status' => $status])->save();

        if ($from !== $status) {
            $this->history->record($invoice, $from, $status, $actor, null, $actor === null ? StatusChangeSource::OneC : null, $meta + ['paid_total' => $paid]);
        }
    }

    /**
     * "Remove the payment allocations first: PAY-… (10 000 000 soʻm)." or null.
     */
    public static function allocationRefusal(SupplierInvoice $invoice): ?string
    {
        $allocations = PaymentAllocation::query()->active()
            ->where('allocatable_type', $invoice->getMorphClass())->where('allocatable_id', $invoice->getKey())
            ->with('payment:id,number')->get();

        if ($allocations->isEmpty()) {
            return null;
        }

        return __('supplier_invoices.errors.has_allocations', [
            'payments' => $allocations->map(fn (PaymentAllocation $allocation): string => ($allocation->payment?->number ?? '—').' ('.OfferDocument::money($allocation->amount).' '.__('crm.documents.currency').')')->implode(', '),
        ]);
    }

    /**
     * Sure targets only (review §7), payable invoices of the payment's company, oldest approval first.
     *
     * @return Collection<int, SupplierInvoice>
     */
    private function targets(Payment $payment): Collection
    {
        $payable = fn () => SupplierInvoice::query()->where('company_id', $payment->company_id)
            ->whereIn('status', array_map(fn ($status) => $status->value, SupplierInvoice::PAYABLE_STATUSES));
        $targets = collect();

        if (filled($payment->basis_external_id)) {
            $targets = $targets->merge($payable()->where('external_1c_id', $payment->basis_external_id)->get());
        }

        $purpose = (string) $payment->purpose;

        if (preg_match_all('/\bSINV-\d{4}-\d{6}\b/u', mb_strtoupper($purpose), $found)) {
            $targets = $targets->merge($payable()->whereIn('number', array_unique($found[0]))->get());
        }

        if ($targets->isEmpty() && $purpose !== '') {
            foreach ($payable()->whereNotNull('supplier_number')->get()->groupBy('supplier_number_key') as $invoices) {
                if ($invoices->count() === 1 && self::mentions($purpose, (string) $invoices->first()->supplier_number)) {
                    $targets->push($invoices->first());
                }
            }
        }

        return $targets->unique('id')->sortBy(fn (SupplierInvoice $invoice): string => ($invoice->approved_at?->format('YmdHis') ?? '9').$invoice->number)->values();
    }

    /**
     * @param  Collection<string, SupplierInvoice>  $invoices
     * @param  array<string, float>  $amounts
     */
    private function apply(Payment $payment, Collection $invoices, array $amounts, AllocationSource $source, ?User $actor): void
    {
        if (($refusal = self::refusal($payment)) !== null) {
            throw new TransitionNotAllowed($refusal);
        }

        if (array_sum($amounts) > (float) $payment->unallocated_amount) {
            throw new TransitionNotAllowed(__('payments.allocate.errors.over_payment', ['amount' => OfferDocument::money((float) $payment->unallocated_amount)]));
        }

        foreach ($amounts as $id => $amount) {
            $invoice = $invoices->get($id);

            if ($invoice === null || $invoice->company_id !== $payment->company_id) {
                throw new TransitionNotAllowed(__('payments.allocate.errors.other_company'));
            }

            if (! in_array($invoice->status, SupplierInvoice::PAYABLE_STATUSES, true)) {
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
            $this->rederive($invoice, $actor, ['payment' => $payment->number, 'amount' => $amount, 'source' => $source->value]);
        }

        PaymentAllocations::recountPayment($payment);
    }

    /**
     * Lock company → payment → invoices (id order).
     *
     * @param  list<string>  $invoiceIds
     * @return array{0: Payment, 1: Collection<string, SupplierInvoice>}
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

        return [$locked, SupplierInvoice::query()->whereKey($invoiceIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')];
    }

    private static function paysSomethingElse(Payment $payment): bool
    {
        return Refund::query()->where('payment_id', $payment->id)->exists()
            || InvestmentPayout::query()->where('payment_id', $payment->id)->exists();
    }

    /**
     * The number as a token of the purpose text ("№ 1452," matches "1452"; not inside "14520").
     */
    private static function mentions(string $purpose, string $number): bool
    {
        $number = trim($number);

        return $number !== '' && (bool) preg_match('/(?<![\p{L}\p{N}])'.preg_quote($number, '/').'(?![\p{L}\p{N}])/iu', $purpose);
    }
}
