<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\PaymentDirection;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Services\Documents\DocumentTotals;
use Illuminate\Database\Eloquent\Builder;

/**
 * F2 — payment matching backlog (original review §2.3, addendum §4): at the month end (or now), the confirmed incoming
 * payments still waiting for finance — an unallocated amount, or a review flag (unknown payer, "Investor toʻlovimi?"
 * and the rest) — imported more than crm.kpi.measures.payment_backlog.sla_hours working hours before. Investment
 * contributions are not backlog. A team figure (count, ≤ 3), credited to every finance user; none waiting = 0.
 * The unallocated amount is rebuilt at the moment from the allocations active then; the flag is its current value.
 */
class PaymentBacklog extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::PaymentBacklog;
    }

    public function compute(string $period): array
    {
        $asOf = self::asOf($period);
        $payments = Payment::query()->where('direction', PaymentDirection::Incoming)->where('status', PaymentStatus::Confirmed)
            ->whereNull('investment_agreement_id')->where('created_at', '<=', $asOf)
            ->with('company:id,legal_name,short_name')
            ->get(['id', 'number', 'company_id', 'payer_name', 'amount', 'review_flag', 'created_at', 'paid_at']);
        $allocated = PaymentAllocation::query()->whereIn('payment_id', $payments->pluck('id')->all())
            ->where('created_at', '<=', $asOf)
            ->where(fn (Builder $query) => $query->whereNull('removed_at')->orWhere('removed_at', '>', $asOf))
            ->selectRaw('payment_id, sum(amount) as allocated')->groupBy('payment_id')->pluck('allocated', 'payment_id');
        $sla = $this->slaHours();
        $row = self::blank(['amount' => 0.0]);

        foreach ($payments as $payment) {
            $unallocated = DocumentTotals::wholeSum(max(0.0, (float) $payment->amount - (float) ($allocated[$payment->id] ?? 0)));
            $flag = $payment->review_flag?->value;

            if (($unallocated <= 0 && $flag === null) || $this->hours->between($payment->created_at, $asOf) <= $sla) {
                continue;
            }

            $row['numerator']++;
            $row['denominator']++;
            $row['count']++;
            $row['hits']++;
            $row['control']['amount'] += $unallocated;
            $row['items'][] = [
                'type' => $payment->getMorphClass(), 'id' => (string) $payment->id, 'number' => $payment->number,
                'client' => $payment->company?->short_name ?: ($payment->company?->legal_name ?? $payment->payer_name),
                'date' => self::day($payment->paid_at), 'date2' => self::day($payment->created_at),
                'result' => $flag !== null ? 'flagged' : 'unallocated', 'flag' => $flag, 'value' => $unallocated, 'hit' => true,
                'working_days' => round($this->hours->daysBetween($payment->created_at, $asOf), 1),
            ];
        }

        unset($row['values']);

        return $this->team($row);
    }
}
