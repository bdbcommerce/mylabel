<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiMeasure;
use App\Enums\SupplierInvoiceStatus;
use App\Models\DocumentStatusHistory;
use App\Models\SupplierInvoice;
use Illuminate\Database\Eloquent\Builder;

/**
 * P5b — supplier invoice first-pass confirmation (addendum §3): each "Confirm match" (a → matched row made by a person,
 * the matched_by user) paired with the decision that followed it: approved (by anyone, incl. "approve anyway"), sent
 * back (returned) or rejected. Counted in the month of that decision, credited to the confirming user; a hit = approved.
 * Confirmations not decided yet are not counted. Credit never uses preparer_ids.
 */
class SupplierInvoiceFirstPass extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::SupplierInvoiceFirstPass;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $morph = (new SupplierInvoice)->getMorphClass();
        $decisions = [SupplierInvoiceStatus::Approved->value, SupplierInvoiceStatus::NeedsReview->value, SupplierInvoiceStatus::Rejected->value];
        $ids = DocumentStatusHistory::query()->where('documentable_type', $morph)->where('from_status', SupplierInvoiceStatus::Matched->value)
            ->whereIn('to_status', $decisions)->where('created_at', '>=', $from)->where('created_at', '<', $to)->distinct()->pluck('documentable_id');

        if ($ids->isEmpty()) {
            return [];
        }

        $rows = DocumentStatusHistory::query()->where('documentable_type', $morph)->whereIn('documentable_id', $ids->all())
            ->where(fn (Builder $query) => $query->whereNull('from_status')->orWhereColumn('from_status', '!=', 'to_status'))
            ->orderBy('created_at')->orderBy('id')->get(['id', 'documentable_id', 'from_status', 'to_status', 'event', 'user_id', 'created_at'])->groupBy('documentable_id');
        $invoices = SupplierInvoice::query()->whereKey($ids->all())->with('company:id,legal_name,short_name')->get(['id', 'number', 'supplier_number', 'company_id'])->keyBy('id');
        $result = [];

        foreach ($rows as $invoiceId => $own) {
            $confirmed = null;

            foreach ($own as $row) {
                if ($row->to_status === SupplierInvoiceStatus::Matched->value) {
                    // A system match (no user) is nobody's confirmation.
                    $confirmed = $row->user_id !== null && $row->from_status !== SupplierInvoiceStatus::Approved->value ? $row : null;

                    continue;
                }

                if ($confirmed === null || $row->from_status !== SupplierInvoiceStatus::Matched->value || ! in_array($row->to_status, $decisions, true)) {
                    continue;
                }

                $decision = $row;
                $by = $confirmed;
                $confirmed = null;

                if ($decision->created_at->lt($from) || $decision->created_at->gte($to)) {
                    continue;
                }

                $invoice = $invoices->get($invoiceId);
                $hit = $decision->to_status === SupplierInvoiceStatus::Approved->value;
                self::add($result, (int) $by->user_id, [
                    'type' => $morph, 'id' => (string) $invoiceId, 'number' => $invoice?->number, 'title' => $invoice?->supplier_number,
                    'client' => $invoice?->company?->short_name ?: $invoice?->company?->legal_name,
                    'date' => self::day($by->created_at), 'date2' => self::day($decision->created_at),
                    'result' => $hit ? 'accepted' : ($decision->event === DocumentHistoryEvent::Returned ? 'returned' : 'rejected'),
                ], $hit);
            }
        }

        return self::finish($result);
    }
}
