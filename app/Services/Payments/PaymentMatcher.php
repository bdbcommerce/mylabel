<?php

namespace App\Services\Payments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\PaymentDirection;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\StatusChangeSource;
use App\Models\ClientInvoice;
use App\Models\Payment;
use App\Services\Documents\StatusRecorder;
use Illuminate\Support\Collection;

/**
 * Auto-match of a 1C payment to client invoices (S11 review §2.2, E4, E7, E13), run once per payment (on its first
 * import as confirmed incoming UZS with a known payer; auto_matched_at). Targets, in priority order:
 *  1. the 1C basis document = an invoice's 1C id;
 *  2. CRM invoice numbers (INV-YYYY-NNNNNN) in the purpose text;
 *  3. only when 1–2 found nothing: 1C invoice numbers in the purpose, among the company's open invoices issued in the
 *     payment's year (1C numbers restart yearly, finding 13); a number that fits more than one invoice is skipped.
 * Never across companies: an invoice of another company raises the "other company's invoice" flag instead. Only open
 * invoices (issued / partly paid) take money, oldest due date first, each up to its remaining amount; the rest stays
 * unallocated (company credit).
 */
class PaymentMatcher
{
    public function __construct(private PaymentAllocations $allocations, private StatusRecorder $history) {}

    public static function eligible(Payment $payment): bool
    {
        return $payment->auto_matched_at === null
            && $payment->direction === PaymentDirection::Incoming
            && $payment->status === PaymentStatus::Confirmed
            && $payment->company_id !== null
            && strtoupper((string) $payment->currency) === 'UZS'
            // S12b G9: investment money never pays invoices.
            && ! $payment->isInvestmentMoney();
    }

    /**
     * Runs inside the importer's transaction.
     */
    public function match(Payment $payment): void
    {
        if (! self::eligible($payment)) {
            return;
        }

        [$targets, $foreign] = $this->targets($payment);

        if ($foreign !== null && $payment->review_flag === null) {
            $payment->forceFill(['review_flag' => PaymentReviewFlag::OtherCompanyInvoice])->save();
            $this->history->event($payment, $payment->status, DocumentHistoryEvent::ChangedInOneC, null, null, StatusChangeSource::OneC, [
                'flag' => PaymentReviewFlag::OtherCompanyInvoice->value, 'invoice' => $foreign->number,
            ]);
        }

        $payment->forceFill(['auto_matched_at' => now()])->save();

        // E6: never more than the company credit (a refund may already hold part of it).
        $left = PaymentAllocations::available($payment);
        $amounts = [];

        foreach ($targets->sortBy(fn (ClientInvoice $invoice): string => ($invoice->due_date?->format('Y-m-d') ?? '9').$invoice->number) as $invoice) {
            if ($left <= 0) {
                break;
            }

            $amount = min($left, $invoice->remaining());

            if ($amount > 0) {
                $amounts[$invoice->id] = $amount;
                $left -= $amount;
            }
        }

        $this->allocations->allocateAuto($payment, $amounts);
    }

    /**
     * @return array{0: Collection<string, ClientInvoice>, 1: ?ClientInvoice} the company's open targets, and an
     *                                                                        invoice of another company it referenced
     */
    private function targets(Payment $payment): array
    {
        $targets = collect();
        $foreign = null;
        $consider = function (?ClientInvoice $invoice) use ($payment, &$targets, &$foreign): void {
            if ($invoice === null) {
                return;
            }

            if ($invoice->company_id !== $payment->company_id) {
                $foreign ??= $invoice;

                return;
            }

            if (in_array($invoice->status, ClientInvoice::OPEN_STATUSES, true)) {
                $targets->put($invoice->id, $invoice);
            }
        };

        if (filled($payment->basis_external_id)) {
            $consider(ClientInvoice::query()->where('external_1c_id', $payment->basis_external_id)->first());
        }

        $purpose = (string) $payment->purpose;

        if (preg_match_all('/\bINV-\d{4}-\d{6}\b/u', mb_strtoupper($purpose), $found)) {
            foreach (array_unique($found[0]) as $number) {
                $consider(ClientInvoice::query()->where('number', $number)->first());
            }
        }

        if ($targets->isEmpty() && $foreign === null && $purpose !== '') {
            $year = ($payment->document_date ?? $payment->paid_at ?? now())->year;
            $candidates = ClientInvoice::query()
                ->where('company_id', $payment->company_id)
                ->whereIn('status', ClientInvoice::OPEN_STATUSES)
                ->whereNotNull('external_1c_number')
                ->whereBetween('issued_at', [now()->setDate($year, 1, 1)->startOfDay(), now()->setDate($year, 12, 31)->endOfDay()])
                ->get();

            foreach ($candidates->groupBy('external_1c_number') as $number => $invoices) {
                if ($invoices->count() === 1 && self::mentions($purpose, (string) $number)) {
                    $targets->put($invoices->first()->id, $invoices->first());
                }
            }
        }

        return [$targets, $foreign];
    }

    /**
     * The 1C number as a token of the purpose text (not inside a longer number): "№ 0000-000123," matches "0000-000123".
     */
    private static function mentions(string $purpose, string $number): bool
    {
        return (bool) preg_match('/(?<![\p{L}\p{N}])'.preg_quote($number, '/').'(?![\p{N}])/u', $purpose);
    }
}
