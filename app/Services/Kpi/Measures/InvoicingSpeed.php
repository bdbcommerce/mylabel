<?php

namespace App\Services\Kpi\Measures;

use App\Enums\ClientInvoiceStatus;
use App\Enums\KpiMeasure;
use App\Enums\OrderStatus;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketStatus;
use App\Models\ClientInvoice;
use App\Models\Delivery;
use App\Models\DocumentStatusHistory;
use App\Models\KpiMonth;
use App\Models\Order;
use App\Models\ServiceTicket;
use App\Services\Kpi\KpiPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * F1 — invoicing speed (addendum §4): items that became billable — a completed delivery with accepted qty
 * (delivered_at), a paid ticket with a billable total (completed_at), a service-only order (its → delivered row) — and
 * were invoiced; credited to client_invoices.issued_by; a hit = issued within crm.kpi.measures.invoicing_speed.sla_hours
 * working hours. An item counts in the month it became billable whenever that month was still open at the invoice's
 * issue (whatever the issue date); one invoiced only after that month was closed counts in the invoice's issue month
 * (exactly one month: nothing lands in a closed month, nothing is lost). Items billable this month and not invoiced
 * yet have nobody to credit: their count is a team control figure
 * (not_invoiced) on every finance user's row. A goods order's remaining services have no single "became billable"
 * moment in the data and are not part of it (said on screen).
 */
class InvoicingSpeed extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::InvoicingSpeed;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $inMonth = fn (Builder $query, string $column) => $query->where($column, '>=', $from)->where($column, '<', $to);

        $current = $this->sources($inMonth);

        // Late: invoices issued this month for items that became billable in an earlier month that was closed first.
        $issued = ClientInvoice::query()->whereNotNull('issued_at')->where('issued_at', '>=', $from)->where('issued_at', '<', $to)
            ->where('status', '!=', ClientInvoiceStatus::Cancelled)->get(['delivery_id', 'service_ticket_id', 'order_id']);
        $closedAt = KpiMonth::query()->whereNotNull('closed_at')->pluck('closed_at', 'period');
        $late = $issued->isEmpty() ? [] : array_values(array_filter(
            $this->sources(fn (Builder $query, string $column) => $query->where($column, '<', $from), [
                'delivery' => $issued->pluck('delivery_id')->filter()->unique()->all(),
                'service_ticket' => $issued->pluck('service_ticket_id')->filter()->unique()->all(),
                'service_only' => $issued->pluck('order_id')->filter()->unique()->all(),
            ]),
            function (array $source) use ($closedAt, $from, $to): bool {
                [, $start, $invoice] = $source;
                $closed = $closedAt->get(KpiPeriods::of($start));

                return $invoice !== null && $invoice->issued_at->gte($from) && $invoice->issued_at->lt($to)
                    && $closed !== null && $invoice->issued_at->gt(CarbonImmutable::parse($closed, config('app.timezone')));
            },
        ));

        $sla = $this->slaHours();
        $result = [];

        // QA retest: an item belongs to the month it became billable whenever that month was still open at the invoice's
        // issue (whatever the issue date); only an invoice issued after that month was closed moves it to the issue month.
        $thisClosed = $closedAt->get(KpiPeriods::of($from));
        $thisClosed = $thisClosed !== null ? CarbonImmutable::parse($thisClosed, config('app.timezone')) : null;
        $current = array_values(array_filter($current, fn (array $source): bool => $source[2] === null || $thisClosed === null || ! $source[2]->issued_at->gt($thisClosed)));

        foreach ([...$current, ...$late] as [$record, $start, $invoice, $kind]) {
            if ($invoice === null || $invoice->issued_by === null) {
                continue;
            }

            $hours = $this->hours->between($start, $invoice->issued_at);
            $hit = $hours <= $sla;
            self::add($result, (int) $invoice->issued_by, [
                'type' => $invoice->getMorphClass(), 'id' => (string) $invoice->id, 'number' => $invoice->number,
                'source' => $kind, 'source_number' => $record->number,
                // The document the invoice bills, under the invoice number (order → delivery, ticket, service-only order).
                'title' => $kind === 'delivery' ? trim(($record->order?->number ?? '').' → '.$record->number, ' →') : $record->number,
                'client' => $record->company?->short_name ?: $record->company?->legal_name,
                'date' => self::day($start), 'date2' => self::day($invoice->issued_at),
                'result' => $hit ? 'on_time' : 'late', 'value' => round($hours, 2), 'value_unit' => 'hours',
                'late_month' => KpiPeriods::of($start) !== KpiPeriods::of($from) ? KpiPeriods::of($start) : null,
            ], $hit, value: $hours);
        }

        // Billable this month and not invoiced yet: nobody to credit, a team control figure.
        $notInvoiced = collect($current)->filter(fn (array $source): bool => $source[2] === null)->count();

        foreach ($this->team(self::blank()) as $userId => $blank) {
            $result[$userId] ??= $blank;
            $result[$userId]['control']['not_invoiced'] = $notInvoiced;
        }

        return self::finish($result);
    }

    /**
     * The billable items with their first issued, not cancelled invoice. $when narrows each source's start column;
     * $ids (optional, by kind) restricts to those records.
     *
     * @param  callable(Builder, string): mixed  $when
     * @param  array<string, list<string>>|null  $ids
     * @return list<array{0: Delivery|ServiceTicket|Order, 1: CarbonImmutable, 2: ?ClientInvoice, 3: string}>
     */
    private function sources(callable $when, ?array $ids = null): array
    {
        $sources = [];

        if ($ids === null || $ids['delivery'] !== []) {
            $deliveries = Delivery::query()->tap(fn (Builder $query) => $query->completed())
                ->tap(fn (Builder $query) => $when($query, 'delivered_at'))
                ->when($ids !== null, fn (Builder $query) => $query->whereKey($ids['delivery']))
                ->whereHas('items', fn (Builder $items) => $items->where('qty_accepted', '>', 0))
                ->with(['company:id,legal_name,short_name', 'order:id,number'])->get(['id', 'number', 'company_id', 'order_id', 'delivered_at']);
            $byDelivery = $this->invoices('delivery_id', $deliveries->pluck('id')->all());

            foreach ($deliveries as $delivery) {
                $sources[] = [$delivery, CarbonImmutable::instance($delivery->delivered_at), $byDelivery->get($delivery->id), 'delivery'];
            }
        }

        if ($ids === null || $ids['service_ticket'] !== []) {
            $tickets = ServiceTicket::query()->whereIn('status', [ServiceTicketStatus::Ready->value, ServiceTicketStatus::Closed->value])
                ->where('billing', ServiceBilling::Paid->value)->where('total', '>', 0)->whereNotNull('company_id')
                ->tap(fn (Builder $query) => $when($query, 'completed_at'))
                ->when($ids !== null, fn (Builder $query) => $query->whereKey($ids['service_ticket']))
                ->with('company:id,legal_name,short_name')->get(['id', 'number', 'company_id', 'completed_at']);
            $byTicket = $this->invoices('service_ticket_id', $tickets->pluck('id')->all());

            foreach ($tickets as $ticket) {
                $sources[] = [$ticket, CarbonImmutable::instance($ticket->completed_at), $byTicket->get($ticket->id), 'service_ticket'];
            }
        }

        if ($ids === null || $ids['service_only'] !== []) {
            $delivered = DocumentStatusHistory::query()->where('documentable_type', (new Order)->getMorphClass())
                ->where('to_status', OrderStatus::Delivered->value)
                ->tap(fn (Builder $query) => $when($query, 'created_at'))
                ->when($ids !== null, fn (Builder $query) => $query->whereIn('documentable_id', $ids['service_only']))
                ->orderBy('id')->get(['documentable_id', 'created_at'])->keyBy('documentable_id');
            $orders = $delivered->isEmpty() ? collect() : Order::query()->whereKey($delivered->keys()->all())->where('status', OrderStatus::Delivered)
                ->with(['items.product', 'company:id,legal_name,short_name'])->get(['id', 'number', 'company_id', 'status'])
                ->filter(fn (Order $order): bool => $order->isServiceOnly());
            $byOrder = $this->invoices('order_id', $orders->pluck('id')->all());

            foreach ($orders as $order) {
                $sources[] = [$order, CarbonImmutable::instance($delivered[$order->id]->created_at), $byOrder->get($order->id), 'service_only'];
            }
        }

        return $sources;
    }

    /**
     * The first issued, not cancelled invoice per key value.
     *
     * @param  list<string>  $ids
     * @return Collection<string, ClientInvoice>
     */
    private function invoices(string $column, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return ClientInvoice::query()->whereIn($column, $ids)->whereNotNull('issued_at')
            ->where('status', '!=', ClientInvoiceStatus::Cancelled)->orderBy('issued_at')
            ->get(['id', 'number', $column, 'issued_at', 'issued_by'])
            ->unique($column)->keyBy(fn (ClientInvoice $invoice): string => (string) $invoice->getAttribute($column));
    }
}
