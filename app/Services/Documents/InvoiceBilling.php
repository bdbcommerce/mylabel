<?php

namespace App\Services\Documents;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DeliveryStatus;
use App\Enums\OrderStatus;
use App\Enums\ProductKind;
use App\Enums\ServiceBilling;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceItem;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ServiceTicket;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What an order still has to bill (S11 roadmap decisions, review §2.1, D1, D3, E11; spec §3.1/§3.3), read-only:
 *  - a completed delivery with accepted qty > 0 and no active (draft or issued-or-later) invoice;
 *  - the service lines (every non-goods line with qty > 0: services, SaaS, delivery price) not yet billed
 *    (billed_service_order_item_id is set on a draft or issued-or-later invoice and cleared on cancel / delete);
 *  - a completed service-only order ("Mark as completed" done): all its service lines;
 *  - "Invoice remaining services" (D3, Q4): accepted / delivered goods orders with unbilled service lines, no pending
 *    delivery, no billable delivery and at least one completed delivery;
 *  - E11: a delivered goods order with no completed delivery was billed outside the CRM: nothing to bill.
 * The due date (D1): the order's terms (0 = the invoice date), else the client card's, else the invoice date.
 * InvoiceWorkflow re-checks all of this under its locks.
 */
class InvoiceBilling
{
    /**
     * @return array{date: CarbonInterface, days: int, basis: string}
     */
    public static function dueDate(?Order $order, ?Company $company, CarbonInterface $issueDay): array
    {
        [$days, $basis] = match (true) {
            $order?->payment_terms_days !== null => [(int) $order->payment_terms_days, 'order'],
            $company?->payment_terms_days !== null => [(int) $company->payment_terms_days, 'company'],
            default => [0, 'none'],
        };

        return ['date' => $issueDay->copy()->startOfDay()->addDays($days), 'days' => $days, 'basis' => $basis];
    }

    /**
     * "15 kun · buyurtma shartlari" / "Hisob-faktura kuni": the due date's basis, for the panel and the issue dialog.
     */
    public static function basisLabel(?int $days, ?string $basis): string
    {
        if ($basis === 'manual') {
            return __('invoices.due.basis.manual');
        }

        if ($basis === null || (int) $days === 0) {
            return __('invoices.due.on_invoice_date');
        }

        return __("invoices.due.basis.{$basis}", ['days' => trans_choice('invoices.due.days', (int) $days, ['count' => (int) $days])]);
    }

    /**
     * Goods lines in SQL, the same rule as OrderItem::isGoods().
     *
     * @param  Builder<OrderItem>  $items
     */
    public static function whereGoods(Builder $items): void
    {
        $items->whereHas('product', fn (Builder $product) => $product->where('kind', '!=', ProductKind::Service->value));
    }

    /**
     * Unbilled service lines (qty > 0) in SQL.
     *
     * @param  Builder<OrderItem>  $items
     */
    public static function whereUnbilledService(Builder $items): void
    {
        $items->where('qty', '>', 0)
            ->where(fn (Builder $query) => $query->whereNull('product_id')
                ->orWhereDoesntHave('product', fn (Builder $product) => $product->where('kind', '!=', ProductKind::Service->value)))
            ->whereNotIn('id', ClientInvoiceItem::query()->whereNotNull('billed_service_order_item_id')->select('billed_service_order_item_id'));
    }

    /**
     * Completed deliveries with accepted goods and no active invoice.
     *
     * @param  Builder<Delivery>  $deliveries
     */
    public static function whereBillableDelivery(Builder $deliveries): void
    {
        $deliveries->completed()
            ->whereHas('items', fn (Builder $items) => $items->where('qty_accepted', '>', 0))
            ->whereDoesntHave('clientInvoices', fn (Builder $invoices) => $invoices->where('status', '!=', ClientInvoiceStatus::Cancelled->value));
    }

    /**
     * S14 (review §5): service tickets ready to bill: ready or closed, paid billing, a billable total > 0 (the header
     * total is the billable lines) and no active invoice. Warranty / internal tickets never qualify.
     *
     * @param  Builder<ServiceTicket>  $tickets
     */
    public static function whereBillableTicket(Builder $tickets): void
    {
        $tickets->whereIn('status', [ServiceTicketStatus::Ready->value, ServiceTicketStatus::Closed->value])
            ->where('billing', ServiceBilling::Paid->value)
            ->whereNotNull('company_id')
            ->where('total', '>', 0)
            ->tap(fn (Builder $query) => self::whereApprovedTicket($query))
            ->whereDoesntHave('clientInvoices', fn (Builder $invoices) => $invoices->where('status', '!=', ClientInvoiceStatus::Cancelled->value));
    }

    /**
     * QA M1: a ticket bills only what the client approved (total ≤ approved_total), or the diagnosis fee of a refusal.
     *
     * @param  Builder<ServiceTicket>  $tickets
     */
    public static function whereApprovedTicket(Builder $tickets): void
    {
        $tickets->where(fn (Builder $query) => $query->where('resolution', ServiceResolution::DeclinedByClient->value)
            ->orWhere(fn (Builder $query) => $query->whereNotNull('approved_total')->whereColumn('total', '<=', 'approved_total')));
    }

    /**
     * Why "Create invoice" isn't possible on this ticket now, or null (InvoiceWorkflow re-checks it under lock).
     */
    public function ticketRefusal(ServiceTicket $ticket): ?string
    {
        return match (true) {
            ! in_array($ticket->status, [ServiceTicketStatus::Ready, ServiceTicketStatus::Closed], true) => __('service.errors.invoice_not_ready'),
            $ticket->billing !== ServiceBilling::Paid || $ticket->company_id === null => __('service.errors.invoice_not_billable'),
            $ticket->billableTotal() <= 0 => __('service.errors.invoice_nothing_billable'),
            // QA M1: only what the client approved is billed (a refusal bills just the announced diagnosis fee).
            $ticket->resolution !== ServiceResolution::DeclinedByClient
                && ($ticket->approved_total === null || $ticket->billableTotal() > (float) $ticket->approved_total) => __('service.errors.invoice_not_approved'),
            default => null,
        };
    }

    /**
     * The order's service lines not billed yet, in line order.
     *
     * @return Collection<int, OrderItem>
     */
    public function unbilledServiceLines(Order $order): Collection
    {
        $order->loadMissing('items.product');
        $billed = $this->billedServiceIds($order);

        return $order->items
            ->filter(fn (OrderItem $item): bool => ! $item->isGoods() && (float) $item->qty > 0 && ! in_array($item->id, $billed, true))
            ->values();
    }

    /**
     * Order item ids of this order's service lines on a draft or issued-or-later invoice.
     *
     * @return list<int>
     */
    public function billedServiceIds(Order $order): array
    {
        return ClientInvoiceItem::query()
            ->whereIn('billed_service_order_item_id', $order->items()->select('id'))
            ->pluck('billed_service_order_item_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @return Collection<int, Delivery>
     */
    public function billableDeliveries(Order $order): Collection
    {
        return $order->deliveries()->tap(fn (Builder $query) => self::whereBillableDelivery($query))->orderBy('delivered_at')->get();
    }

    /**
     * E11: delivered before S10 (goods, no completed delivery): billed outside the CRM, never offered here.
     */
    public function isBilledOutsideCrm(Order $order): bool
    {
        return $order->status === OrderStatus::Delivered
            && ! $order->isServiceOnly()
            && ! $order->deliveries()->completed()->exists();
    }

    /**
     * D3: billing this delivery leaves no other billable delivery of a fully delivered order, so the order's unbilled
     * service lines go on its invoice, ticked and locked.
     */
    public function locksServices(Order $order, Delivery $delivery): bool
    {
        return $order->status === OrderStatus::Delivered
            && ! $this->billableDeliveries($order)->contains(fn (Delivery $other): bool => $other->id !== $delivery->id);
    }

    /**
     * Services ticked by default on a new delivery invoice: on the order's first invoice, or locked (D3).
     */
    public function ticksServicesByDefault(Order $order, Delivery $delivery): bool
    {
        return $this->locksServices($order, $delivery)
            || ! ClientInvoice::query()->where('order_id', $order->id)->active()->exists();
    }

    /**
     * A completed service-only order ("Mark as completed") with service lines still to bill.
     */
    public function canBillServiceOnly(Order $order): bool
    {
        return $order->status === OrderStatus::Delivered && $order->isServiceOnly() && $this->unbilledServiceLines($order)->isNotEmpty();
    }

    /**
     * "Invoice remaining services" (D3, Q4): a goods order, accepted or delivered, with unbilled service lines, nothing
     * pending, no billable delivery left, and at least one completed delivery (so it never shows before the goods went
     * out, and never on E11 orders).
     */
    public function canBillRemainingServices(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::Accepted, OrderStatus::Delivered], true)
            && ! $order->isServiceOnly()
            && $this->unbilledServiceLines($order)->isNotEmpty()
            && ! $order->deliveries()->where('status', DeliveryStatus::Pending)->exists()
            && $this->billableDeliveries($order)->isEmpty()
            && $order->deliveries()->completed()->exists();
    }

    /**
     * The "To be invoiced" queue (spec Q2), oldest first: billable deliveries, completed service-only orders with
     * unbilled lines, and goods orders with remaining services. Estimate = accepted amounts (+ services that would be
     * ticked by default) / the unbilled service lines.
     *
     * @return Collection<int, array{kind: string, key: string, order: ?Order, delivery: ?Delivery, ticket?: ServiceTicket, company: ?Company, completed_at: ?CarbonInterface, estimate: float, lines: int}>
     */
    public function queue(): Collection
    {
        $rows = collect();

        $deliveries = Delivery::query()->tap(fn (Builder $query) => self::whereBillableDelivery($query))
            ->with(['order.items.product', 'order.company', 'items'])->get();

        foreach ($deliveries as $delivery) {
            $order = $delivery->order;
            $services = $this->ticksServicesByDefault($order, $delivery) ? $this->unbilledServiceLines($order) : collect();
            $accepted = $delivery->items->filter(fn ($item): bool => (float) $item->qty_accepted > 0);

            $rows->push([
                'kind' => 'delivery',
                'key' => 'delivery-'.$delivery->id,
                'order' => $order,
                'delivery' => $delivery,
                'company' => $order->company,
                'completed_at' => $delivery->delivered_at,
                'estimate' => (float) $accepted->sum(fn ($item): float => (float) $item->line_total) + (float) $services->sum(fn (OrderItem $item): float => (float) $item->line_total),
                'lines' => $accepted->count() + $services->count(),
            ]);
        }

        $orders = Order::query()
            ->whereIn('status', [OrderStatus::Accepted, OrderStatus::Delivered])
            ->whereHas('items', fn (Builder $items) => self::whereUnbilledService($items))
            ->with(['items.product', 'company'])
            ->get();

        foreach ($orders as $order) {
            $kind = match (true) {
                $this->canBillServiceOnly($order) => 'service_only',
                $this->canBillRemainingServices($order) => 'remaining',
                default => null,
            };

            if ($kind === null) {
                continue;
            }

            $services = $this->unbilledServiceLines($order);
            $rows->push([
                'kind' => $kind,
                'key' => $kind.'-'.$order->id,
                'order' => $order,
                'delivery' => null,
                'company' => $order->company,
                'completed_at' => $kind === 'service_only'
                    ? ($order->statusHistory()->where('to_status', OrderStatus::Delivered->value)->latest('created_at')->value('created_at') ?? $order->updated_at)
                    : $order->deliveries()->completed()->max('delivered_at'),
                'estimate' => (float) $services->sum(fn (OrderItem $item): float => (float) $item->line_total),
                'lines' => $services->count(),
            ]);
        }

        // S14: paid service tickets ready or closed with nothing billed yet.
        $tickets = ServiceTicket::query()->tap(fn (Builder $query) => self::whereBillableTicket($query))->with(['company', 'items'])->get();

        foreach ($tickets as $ticket) {
            $billable = $ticket->items->where('is_billable', true);

            $rows->push([
                'kind' => 'service_ticket',
                'key' => 'service-ticket-'.$ticket->id,
                'order' => null,
                'delivery' => null,
                'ticket' => $ticket,
                'company' => $ticket->company,
                'completed_at' => $ticket->completed_at ?? $ticket->updated_at,
                'estimate' => (float) $billable->sum(fn ($item): float => (float) $item->line_total),
                'lines' => $billable->count(),
            ]);
        }

        return $rows->sortBy(fn (array $row): string => (string) ($row['completed_at'] instanceof CarbonInterface ? $row['completed_at']->format('YmdHis') : $row['completed_at']))->values();
    }

    /**
     * The Invoices sidebar badge (admin, finance): the queue's size.
     */
    public function queueCount(): int
    {
        $deliveries = Delivery::query()->tap(fn (Builder $query) => self::whereBillableDelivery($query))->count();

        $orders = Order::query()
            ->whereIn('status', [OrderStatus::Accepted, OrderStatus::Delivered])
            ->whereHas('items', fn (Builder $items) => self::whereUnbilledService($items))
            ->whereDoesntHave('deliveries', fn (Builder $query) => self::whereBillableDelivery($query))
            ->with('items.product')
            ->get()
            ->filter(fn (Order $order): bool => $this->canBillServiceOnly($order) || $this->canBillRemainingServices($order))
            ->count();

        $tickets = ServiceTicket::query()->tap(fn (Builder $query) => self::whereBillableTicket($query))->count();

        return $deliveries + $orders + $tickets;
    }

    /**
     * The order panel's "Invoices" section (spec §3.3): one row per completed delivery (billable, billed, or nothing
     * accepted), pending deliveries, each service line with its invoice, the billing summary and what may be created.
     *
     * @return array{deliveries: list<array<string, mixed>>, services: list<array{item: OrderItem, invoice: ?ClientInvoice}>, summary: array{total: float, invoiced: float, invoiced_count: int, paid: float, unbilled: float}, service_only: bool, can_bill_service_only: bool, can_bill_remaining: bool, outside_crm: bool, services_locked_next: bool, awaiting_completion: bool}
     */
    public function orderSection(Order $order): array
    {
        $order->loadMissing('items.product');
        $invoices = ClientInvoice::query()->where('order_id', $order->id)->with('items')->latest()->get();
        $active = $invoices->where('status', '!=', ClientInvoiceStatus::Cancelled);
        $issued = $active->where('status', '!=', ClientInvoiceStatus::Draft);
        $serviceInvoice = [];

        foreach ($active as $invoice) {
            foreach ($invoice->items as $line) {
                if ($line->billed_service_order_item_id !== null) {
                    $serviceInvoice[(int) $line->billed_service_order_item_id] = $invoice;
                }
            }
        }

        $deliveries = $order->deliveries()->with('items')->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Delivered, DeliveryStatus::Partial])->orderBy('created_at')->get()
            ->map(function (Delivery $delivery) use ($active): array {
                $accepted = $delivery->items->filter(fn ($item): bool => (float) $item->qty_accepted > 0);

                return [
                    'delivery' => $delivery,
                    'state' => match (true) {
                        $delivery->status === DeliveryStatus::Pending => 'pending',
                        $accepted->isEmpty() => 'nothing_accepted',
                        $active->firstWhere('delivery_id', $delivery->id) !== null => 'billed',
                        default => 'billable',
                    },
                    'invoice' => $active->firstWhere('delivery_id', $delivery->id),
                    'accepted_lines' => $accepted->count(),
                    'amount' => (float) $accepted->sum(fn ($item): float => (float) $item->line_total),
                ];
            })->values()->all();

        $services = $order->items->filter(fn (OrderItem $item): bool => ! $item->isGoods() && (float) $item->qty > 0)
            ->map(fn (OrderItem $item): array => ['item' => $item, 'invoice' => $serviceInvoice[$item->id] ?? null])->values()->all();

        $invoicedTotal = (float) $issued->sum(fn (ClientInvoice $invoice): float => (float) $invoice->total);
        $billable = collect($deliveries)->where('state', 'billable');
        $serviceOnly = $order->isServiceOnly();

        return [
            'deliveries' => $deliveries,
            'services' => $services,
            'summary' => [
                'total' => (float) $order->total,
                'invoiced' => $invoicedTotal,
                'invoiced_count' => $issued->count(),
                'paid' => (float) $issued->sum(fn (ClientInvoice $invoice): float => (float) $invoice->paid_total),
                'unbilled' => max(0.0, (float) $order->total - $invoicedTotal),
            ],
            'service_only' => $serviceOnly,
            'can_bill_service_only' => $this->canBillServiceOnly($order),
            'can_bill_remaining' => $this->canBillRemainingServices($order),
            'outside_crm' => $this->isBilledOutsideCrm($order),
            // Unbilled services will ride, locked, on the invoice of the delivery that completes the order (D3 hint).
            'services_locked_next' => ! $serviceOnly && collect($services)->contains(fn (array $row): bool => $row['invoice'] === null)
                && ($order->status === OrderStatus::Accepted || $billable->count() === 1),
            'awaiting_completion' => $serviceOnly && $order->status === OrderStatus::Accepted,
        ];
    }
}
