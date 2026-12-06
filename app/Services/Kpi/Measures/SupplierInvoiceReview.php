<?php

namespace App\Services\Kpi\Measures;

use App\Enums\KpiMeasure;
use App\Enums\SupplierInvoiceCheck;
use App\Enums\SupplierInvoiceStatus;
use App\Models\DocumentStatusHistory;
use App\Models\SupplierInvoice;
use Illuminate\Database\Eloquent\Builder;

/**
 * P5a — supplier invoice review turnaround (addendum §3): every entry of an invoice into needs_review (after the read,
 * or sent back by finance) paired with the next → matched or → rejected row made by a person; working hours between
 * them, counted in the month of that row and credited to its user. An entry whose checks name qty_over_received (the
 * goods have not arrived yet) is left out (footer). Median, ≤ 8 working hours; the share within 2 working days
 * (sla_hours) is the line under it.
 */
class SupplierInvoiceReview extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::SupplierInvoiceReview;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $morph = (new SupplierInvoice)->getMorphClass();
        $ends = [SupplierInvoiceStatus::Matched->value, SupplierInvoiceStatus::Rejected->value];
        $ids = DocumentStatusHistory::query()->where('documentable_type', $morph)->whereIn('to_status', $ends)->whereNotNull('user_id')
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)->distinct()->pluck('documentable_id');

        if ($ids->isEmpty()) {
            return [];
        }

        $rows = DocumentStatusHistory::query()->where('documentable_type', $morph)->whereIn('documentable_id', $ids->all())
            ->where(fn (Builder $query) => $query->whereNull('from_status')->orWhereColumn('from_status', '!=', 'to_status'))
            ->orderBy('created_at')->orderBy('id')->get(['id', 'documentable_id', 'to_status', 'user_id', 'meta', 'created_at'])->groupBy('documentable_id');
        $invoices = SupplierInvoice::query()->whereKey($ids->all())->with('company:id,legal_name,short_name')->get(['id', 'number', 'supplier_number', 'company_id'])->keyBy('id');
        $sla = $this->slaHours();
        $result = [];

        foreach ($rows as $invoiceId => $own) {
            $entry = null;

            foreach ($own as $row) {
                if ($row->to_status === SupplierInvoiceStatus::NeedsReview->value) {
                    $entry = $row;

                    continue;
                }

                if ($entry === null || ! in_array($row->to_status, $ends, true)) {
                    continue;
                }

                $end = $row;
                $start = $entry;
                $entry = null;

                if ($end->user_id === null || $end->created_at->lt($from) || $end->created_at->gte($to)) {
                    continue;
                }

                if (in_array(SupplierInvoiceCheck::QtyOverReceived->value, (array) ($start->meta['checks'] ?? []), true)) {
                    self::exclude($result, (int) $end->user_id, 'goods_not_received');

                    continue;
                }

                $invoice = $invoices->get($invoiceId);
                $hours = $this->hours->between($start->created_at, $end->created_at);
                $hit = $hours <= $sla;
                self::add($result, (int) $end->user_id, [
                    'type' => $morph, 'id' => (string) $invoiceId, 'number' => $invoice?->number, 'title' => $invoice?->supplier_number,
                    'client' => $invoice?->company?->short_name ?: $invoice?->company?->legal_name,
                    'date' => self::day($start->created_at), 'date2' => self::day($end->created_at),
                    'result' => $hit ? 'on_time' : 'late', 'value' => round($hours, 2), 'value_unit' => 'hours',
                ], $hit, value: $hours);
            }
        }

        return self::finish($result);
    }
}
