<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiMeasure;
use App\Enums\SupplierInvoiceStatus;
use App\Models\DocumentStatusHistory;
use App\Models\SupplierInvoice;

/**
 * F6 — clean supplier invoices decided in time (addendum §3 / §4): decisions this month on clean invoices
 * (has_exceptions false, not a prepayment) — the matched → approved row (approved / self_approved) or the "Send back"
 * row (returned) — credited to the user of that row; the value = working hours from supplier_invoices.matched_at to
 * the decision; the figure = their median (≤ 8 h). Counterweight: when invoices this user approved were reopened
 * (reopened rows) crm.kpi.measures.supplier_invoice_approval.reopen_limit times or more in the month, the score is 0.
 */
class SupplierInvoiceApproval extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::SupplierInvoiceApproval;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $type = (new SupplierInvoice)->getMorphClass();
        $approvals = [DocumentHistoryEvent::Approved->value, DocumentHistoryEvent::SelfApproved->value];
        $decisions = DocumentStatusHistory::query()->where('documentable_type', $type)
            ->where('from_status', SupplierInvoiceStatus::Matched->value)->whereNotNull('user_id')
            ->where(fn ($query) => $query->whereIn('event', $approvals)->orWhere('event', DocumentHistoryEvent::Returned->value))
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->orderBy('id')->get(['id', 'documentable_id', 'user_id', 'event', 'created_at']);
        $result = [];

        if ($decisions->isNotEmpty()) {
            $invoices = SupplierInvoice::query()->whereKey($decisions->pluck('documentable_id')->unique()->all())
                ->where('has_exceptions', false)->where('is_prepayment', false)->whereNotNull('matched_at')
                ->with('company:id,legal_name,short_name')->get(['id', 'number', 'company_id', 'matched_at'])->keyBy('id');
            $target = (float) config('crm.kpi.measures.supplier_invoice_approval.target', 8);

            foreach ($decisions as $decision) {
                $invoice = $invoices->get($decision->documentable_id);

                if ($invoice === null || $invoice->matched_at->gt($decision->created_at)) {
                    continue;
                }

                $hours = $this->hours->between($invoice->matched_at, $decision->created_at);
                $hit = $hours <= $target;
                self::add($result, (int) $decision->user_id, [
                    'type' => $type, 'id' => (string) $invoice->id, 'number' => $invoice->number,
                    'client' => $invoice->company?->short_name ?: $invoice->company?->legal_name,
                    'date' => self::day($invoice->matched_at), 'date2' => self::day($decision->created_at),
                    'result' => $decision->event === DocumentHistoryEvent::Returned ? 'returned' : ($hit ? 'on_time' : 'late'),
                    'value' => round($hours, 2), 'value_unit' => 'hours',
                ], $hit, value: $hours);
            }
        }

        // Reopened approvals in the month, credited to whoever approved before the reopen.
        $reopened = DocumentStatusHistory::query()->where('documentable_type', $type)
            ->where('event', DocumentHistoryEvent::Reopened->value)->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->get(['id', 'documentable_id']);

        if ($reopened->isNotEmpty()) {
            $previous = DocumentStatusHistory::query()->where('documentable_type', $type)
                ->whereIn('documentable_id', $reopened->pluck('documentable_id')->unique()->all())->whereIn('event', $approvals)
                ->whereNotNull('user_id')->orderBy('id')->get(['id', 'documentable_id', 'user_id'])->groupBy('documentable_id');
            $limit = (int) config('crm.kpi.measures.supplier_invoice_approval.reopen_limit', 3);

            foreach ($reopened as $row) {
                $approver = $previous->get($row->documentable_id)?->filter(fn ($approval): bool => $approval->id < $row->id)->last();

                if ($approver === null) {
                    continue;
                }

                $userId = (int) $approver->user_id;
                $result[$userId] ??= self::blank();
                $result[$userId]['control']['reopened'] = (int) ($result[$userId]['control']['reopened'] ?? 0) + 1;
                $result[$userId]['force_zero'] = $result[$userId]['control']['reopened'] >= $limit;
            }
        }

        return self::finish($result);
    }
}
