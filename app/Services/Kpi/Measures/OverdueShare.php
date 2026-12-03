<?php

namespace App\Services\Kpi\Measures;

use App\Enums\ClientInvoiceStatus;
use App\Enums\KpiMeasure;
use App\Enums\PaymentStatus;
use App\Models\ClientInvoice;
use App\Models\PaymentAllocation;
use App\Services\Documents\DocumentTotals;
use App\Services\Kpi\KpiPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * S2 — overdue receivables of my clients (original review §2.1; addendum §2.4): at month end (or now, for the
 * running month), Σ remaining of the manager's open invoices past their due date ÷ Σ remaining of all their open
 * invoices. "Open at month end" is rebuilt from the dates: issued before it, not cancelled by then, and its remaining
 * amount = total − the allocations of confirmed payments active at that moment. Overdue = the due date is before
 * that day (Tashkent, no grace, as the S11 filter). Credited to client_invoices.manager_id; service-ticket invoices
 * are left out (counted as excluded).
 */
class OverdueShare implements MeasureCalculator
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::OverdueShare;
    }

    public function compute(string $period): array
    {
        $end = KpiPeriods::end($period);
        $now = CarbonImmutable::now(config('app.timezone'));
        $asOf = $now->lessThan($end) ? $now : $end;
        $day = ($asOf->equalTo($end) ? $end->subSecond() : $asOf)->toDateString();

        $invoices = ClientInvoice::query()
            ->whereNotNull('manager_id')->whereNotNull('issued_at')->where('issued_at', '<', $asOf)
            ->where('status', '!=', ClientInvoiceStatus::Draft)
            ->where(fn (Builder $query) => $query->whereNull('cancelled_at')->orWhere('cancelled_at', '>=', $asOf))
            // Paid with no change since before the moment: paid then too.
            ->where(fn (Builder $query) => $query->where('status', '!=', ClientInvoiceStatus::Paid)->orWhere('updated_at', '>=', $asOf))
            ->with('company:id,legal_name,short_name')
            ->get(['id', 'number', 'manager_id', 'company_id', 'order_id', 'service_ticket_id', 'due_date', 'total', 'currency', 'status', 'cancelled_at']);

        $paid = PaymentAllocation::query()
            ->where('allocatable_type', (new ClientInvoice)->getMorphClass())
            ->whereIn('allocatable_id', $invoices->pluck('id')->all())
            ->where('created_at', '<=', $asOf)
            ->where(fn (Builder $query) => $query->whereNull('removed_at')->orWhere('removed_at', '>', $asOf))
            ->whereHas('payment', fn (Builder $query) => $query->where('status', PaymentStatus::Confirmed))
            ->selectRaw('allocatable_id, sum(amount) as paid')->groupBy('allocatable_id')->pluck('paid', 'allocatable_id');

        $result = [];

        foreach ($invoices as $invoice) {
            $remaining = DocumentTotals::wholeSum(max(0.0, (float) $invoice->total - (float) ($paid[$invoice->id] ?? 0)));

            if ($remaining <= 0 || strtoupper((string) $invoice->currency) !== 'UZS') {
                continue;
            }

            $userId = (int) $invoice->manager_id;
            $result[$userId] ??= ['numerator' => 0.0, 'denominator' => 0.0, 'count' => 0, 'hits' => 0, 'items' => [], 'excluded' => [], 'control' => []];

            // Addendum §2.4: a repair invoice carries the ticket's manager, who got no plus for it: not this measure.
            if ($invoice->service_ticket_id !== null || $invoice->order_id === null) {
                $result[$userId]['excluded']['service_ticket_invoice'] = ($result[$userId]['excluded']['service_ticket_invoice'] ?? 0) + 1;

                continue;
            }

            $due = $invoice->due_date?->toDateString();
            $overdue = $due !== null && $due < $day;
            $daysOverdue = $overdue ? (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($day)) : 0;

            $result[$userId]['denominator'] += $remaining;
            $result[$userId]['count']++;

            if ($overdue) {
                $result[$userId]['numerator'] += $remaining;
                $result[$userId]['hits']++;
            }

            $result[$userId]['items'][] = [
                'type' => $invoice->getMorphClass(), 'id' => (string) $invoice->id, 'number' => $invoice->number,
                'client' => $invoice->company?->short_name ?: $invoice->company?->legal_name,
                'date' => $due, 'date2' => null,
                'result' => $overdue ? 'overdue' : 'on_time', 'days' => $daysOverdue,
                'value' => $remaining, 'hit' => $overdue,
            ];
        }

        // Only managers with open invoices of their own have a figure; ticket-only rows keep their excluded count.
        return $result;
    }
}
