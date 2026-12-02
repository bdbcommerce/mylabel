<?php

namespace App\Services\Kpi;

use App\Enums\KpiCause;
use App\Enums\KpiCode;
use App\Enums\KpiTrigger;
use App\Jobs\EvaluateKpiSource;
use App\Models\ClientInvoice;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The KPI hooks (S15a Part A review §5.2): called inside the business transaction, they only mark the source dirty
 * (one kpi_sources upsert, the first event time kept) and, after commit, queue its evaluation. Nothing here reads or
 * locks anything else, so a hook cannot deadlock and rolls back with its transaction. kpi:reconcile picks up a mark
 * whose job was lost.
 *
 * Sources: an order (sales revenue) for an invoice with an order; the invoice itself (service revenue) for a
 * service-ticket invoice. Other invoices (none today) are ignored. A removal passes its cause (who / why money left)
 * and payment, kept with the mark for the minus row.
 */
class KpiDirty
{
    public function invoice(ClientInvoice $invoice, ?User $actor, KpiTrigger $trigger, ?KpiCause $cause = null, ?string $causeText = null, ?string $paymentId = null): void
    {
        $context = [$actor, $trigger, $cause, $causeText, $paymentId];

        if ($invoice->order_id !== null) {
            $this->mark((new Order)->getMorphClass(), (string) $invoice->order_id, KpiCode::SalesRevenue, $invoice->company_id, null, ...$context);

            return;
        }

        if ($invoice->service_ticket_id !== null) {
            $this->mark($invoice->getMorphClass(), (string) $invoice->id, KpiCode::ServiceRevenue, $invoice->company_id, (string) $invoice->service_ticket_id, ...$context);
        }
    }

    public function order(Order $order, ?User $actor, KpiTrigger $trigger): void
    {
        $this->mark($order->getMorphClass(), (string) $order->id, KpiCode::SalesRevenue, $order->company_id, null, $actor, $trigger);
    }

    private function mark(string $type, string $id, KpiCode $code, ?int $companyId, ?string $ticketId, ?User $actor, KpiTrigger $trigger, ?KpiCause $cause = null, ?string $causeText = null, ?string $paymentId = null): void
    {
        $now = now();
        $mark = [
            'dirty_at' => $now, 'dirty_trigger' => $trigger->value, 'dirty_by' => $actor?->id, 'dirty_cause' => $cause?->value,
            'dirty_cause_text' => $causeText !== null ? mb_substr($causeText, 0, 1000) : null, 'dirty_payment_id' => $paymentId, 'updated_at' => $now,
        ];

        DB::table('kpi_sources')->insertOrIgnore([
            'source_type' => $type, 'source_id' => $id, 'kpi_code' => $code->value, 'company_id' => $companyId,
            'service_ticket_id' => $ticketId, 'created_at' => $now, ...$mark,
        ]);
        // An existing source: the first mark since the last evaluation keeps its time (the KPI event time, M7).
        DB::table('kpi_sources')->where('source_type', $type)->where('source_id', $id)->whereNull('dirty_at')->update($mark);

        // A removal reached a source already marked (e.g. by its allocation): keep the time, record why money left.
        if ($cause !== null) {
            DB::table('kpi_sources')->where('source_type', $type)->where('source_id', $id)->whereNull('dirty_cause')
                ->update(['dirty_cause' => $cause->value, 'dirty_cause_text' => $mark['dirty_cause_text'], 'dirty_payment_id' => $paymentId]);
        }

        DB::afterCommit(fn () => EvaluateKpiSource::dispatch($type, $id));
    }
}
