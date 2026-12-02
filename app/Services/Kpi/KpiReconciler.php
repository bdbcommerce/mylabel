<?php

namespace App\Services\Kpi;

use App\Enums\ClientInvoiceStatus;
use App\Enums\KpiTrigger;
use App\Enums\OrderStatus;
use App\Models\ClientInvoice;
use App\Models\KpiSource;
use App\Models\Order;
use Throwable;

/**
 * The KPI safety net (S15a review §5.2, §5.3): evaluates every source still marked dirty (a lost or failed job), and
 * at go-live (--all) every delivered order, every service-ticket invoice that was ever paid and every source already
 * counted. Same code as the live evaluation, so re-running it changes nothing.
 */
class KpiReconciler
{
    public function __construct(private KpiEvaluator $evaluator) {}

    /**
     * @return array{evaluated: int, written: int, failed: int}
     */
    public function dirty(): array
    {
        $result = ['evaluated' => 0, 'written' => 0, 'failed' => 0];

        KpiSource::query()->whereNotNull('dirty_at')->orderBy('id')->select(['id', 'source_type', 'source_id'])
            ->lazyById()
            ->each(function (KpiSource $source) use (&$result): void {
                $this->run($source->source_type, $source->source_id, KpiTrigger::Reconcile, $result);
            });

        return $result;
    }

    /**
     * @return array{evaluated: int, written: int, failed: int}
     */
    public function all(): array
    {
        $result = ['evaluated' => 0, 'written' => 0, 'failed' => 0];
        $orderType = (new Order)->getMorphClass();
        $invoiceType = (new ClientInvoice)->getMorphClass();

        // Sources marked before go-live (hooks ran, no evaluation yet) are part of the backfill too.
        KpiSource::query()->whereNotNull('dirty_at')->select(['id', 'source_type', 'source_id'])->lazyById()
            ->each(function (KpiSource $source) use (&$result): void {
                $this->run($source->source_type, $source->source_id, KpiTrigger::Backfill, $result);
            });

        Order::query()->where('status', OrderStatus::Delivered)->select('id')->lazyById()
            ->each(function (Order $order) use ($orderType, &$result): void {
                $this->run($orderType, (string) $order->id, KpiTrigger::Backfill, $result);
            });

        ClientInvoice::query()->whereNotNull('service_ticket_id')->whereNull('order_id')
            ->whereIn('status', [ClientInvoiceStatus::Paid, ClientInvoiceStatus::PartiallyPaid])
            ->select('id')->lazyById()
            ->each(function (ClientInvoice $invoice) use ($invoiceType, &$result): void {
                $this->run($invoiceType, (string) $invoice->id, KpiTrigger::Backfill, $result);
            });

        // Anything counted whose source left the lists above (a cancelled ticket invoice…).
        KpiSource::query()->where('counted_amount', '!=', 0)->select(['id', 'source_type', 'source_id'])->lazyById()
            ->each(function (KpiSource $source) use (&$result): void {
                $this->run($source->source_type, $source->source_id, KpiTrigger::Backfill, $result);
            });

        return $result;
    }

    /**
     * @param  array{evaluated: int, written: int, failed: int}  $result
     */
    private function run(string $type, string $id, KpiTrigger $trigger, array &$result): void
    {
        $result['evaluated']++;

        try {
            if ($this->evaluator->evaluate($type, $id, $trigger, backfill: $trigger === KpiTrigger::Backfill) !== null) {
                $result['written']++;
            }
        } catch (Throwable $exception) {
            $result['failed']++;
            report($exception);
        }
    }
}
