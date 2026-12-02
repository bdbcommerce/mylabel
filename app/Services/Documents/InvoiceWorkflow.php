<?php

namespace App\Services\Documents;

use App\Enums\ClientInvoiceStatus;
use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiCause;
use App\Enums\KpiTrigger;
use App\Enums\OrderStatus;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceItem;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DocumentSequence;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentAllocation;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Kpi\KpiDirty;
use App\Services\OneC\InvoiceSync;
use App\Services\Settings\CompanyDetails;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The only writer of client_invoices.status apart from payment allocation (S11 review §2.1): draft → issued (number
 * from DocumentSequence, due date D1, snapshots, queued for 1C; total 0 → paid) → cancelled (reason, no active
 * allocations, never sent to 1C), or a draft deleted (soft; nothing was numbered or sent). Every change runs in a
 * transaction and locks in the order company → order → delivery → invoice (review §4.3), re-checks the state inside
 * the lock and writes status history. Each method authorises through ClientInvoicePolicy (admin, finance).
 *
 * Lines: a delivery invoice copies the delivery's accepted lines (qty and amounts, F12/E9) at the order's prices and
 * adds the ticked service lines in full (order-line amounts); a service invoice (completed service-only order, or
 * "Invoice remaining services", D3) takes every unbilled service line. Service lines carry
 * billed_service_order_item_id (unique), so each is billed once; cancelling / deleting frees them.
 */
class InvoiceWorkflow
{
    public function __construct(
        private StatusRecorder $history,
        private InvoiceBilling $billing,
        private InvoiceSync $oneC,
    ) {}

    /**
     * "Create invoice" on a completed delivery with accepted goods: a draft with its accepted lines, plus the order's
     * unbilled service lines when they are ticked by default (first invoice of the order, or the D3 lock).
     *
     * @throws DeliveryAlreadyBilled|TransitionNotAllowed
     */
    public function createForDelivery(Delivery $delivery, User $actor): ClientInvoice
    {
        Gate::forUser($actor)->authorize('create', ClientInvoice::class);

        return DB::transaction(function () use ($delivery, $actor): ClientInvoice {
            [$company, $order, $row] = $this->lockChain($delivery->order_id, $delivery->id);

            if ($row === null || ! $row->isCompleted()) {
                throw new TransitionNotAllowed(__('invoices.errors.delivery_not_completed'));
            }

            $row->load('items.orderItem.product');
            $accepted = $row->items->filter(fn (DeliveryItem $item): bool => (float) $item->qty_accepted > 0)->values();

            if ($accepted->isEmpty()) {
                throw new TransitionNotAllowed(__('invoices.errors.nothing_accepted'));
            }

            $this->refuseIfBilled($row);

            $services = $this->billing->ticksServicesByDefault($order, $row) ? $this->billing->unbilledServiceLines($order) : collect();
            $invoice = $this->newDraft($company, $order, $actor, $row);

            $this->writeLines($invoice, $accepted, $services);

            return $invoice;
        });
    }

    /**
     * "Create invoice" on a completed service-only order, or "Invoice remaining services" (D3) on a goods order:
     * a draft with every unbilled service line, all locked.
     *
     * @throws TransitionNotAllowed
     */
    public function createForServices(Order $order, User $actor): ClientInvoice
    {
        Gate::forUser($actor)->authorize('create', ClientInvoice::class);

        return DB::transaction(function () use ($order, $actor): ClientInvoice {
            [$company, $locked] = $this->lockChain($order->id);
            $locked->load('items.product');

            if (! $this->billing->canBillServiceOnly($locked) && ! $this->billing->canBillRemainingServices($locked)) {
                $draft = ClientInvoice::query()->where('order_id', $locked->id)->whereNull('delivery_id')->active()->latest()->first();

                if ($draft !== null) {
                    throw new DeliveryAlreadyBilled(__('invoices.errors.services_already_billed', ['number' => $draft->displayNumber()]), $draft);
                }

                throw new TransitionNotAllowed(__('invoices.errors.no_services_to_bill'));
            }

            $invoice = $this->newDraft($company, $locked, $actor, null);
            $this->writeLines($invoice, collect(), $this->billing->unbilledServiceLines($locked));

            return $invoice;
        });
    }

    /**
     * S14 Q7: "Create invoice" on a service ticket (the third invoice source, review §5): a paid ticket (or a refused
     * one with a diagnosis fee) that is ready or closed, with a billable total > 0 and no active invoice. Every
     * billable line at the ticket's prices (service_ticket_item_id set), no order, the client's current-year annual
     * contract when one exists, the ticket's language. Warranty / internal tickets are never billed. Locks company →
     * ticket.
     *
     * @throws DeliveryAlreadyBilled|TransitionNotAllowed
     */
    public function createForServiceTicket(ServiceTicket $ticket, User $actor): ClientInvoice
    {
        Gate::forUser($actor)->authorize('create', ClientInvoice::class);

        if (! $ticket->isVisibleTo($actor)) {
            throw new TransitionNotAllowed(__('service.errors.gone'));
        }

        return DB::transaction(function () use ($ticket, $actor): ClientInvoice {
            $company = $ticket->company_id === null ? null : Company::withTrashed()->whereKey($ticket->company_id)->lockForUpdate()->first();
            $row = ServiceTicket::query()->whereKey($ticket->id)->lockForUpdate()->first();

            if ($company === null || $row === null) {
                throw new TransitionNotAllowed(__('service.errors.invoice_needs_client'));
            }

            if (($refusal = $this->billing->ticketRefusal($row)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            $existing = ClientInvoice::query()->where('service_ticket_id', $row->id)->active()->first();

            if ($existing !== null) {
                throw new DeliveryAlreadyBilled(__('service.errors.invoice_exists', ['number' => $existing->displayNumber()]), $existing);
            }

            $due = InvoiceBilling::dueDate(null, $company, today());
            $contract = app(SalesContracts::class)->annualContract($company, (int) now()->year);

            $invoice = ClientInvoice::query()->create([
                'status' => ClientInvoiceStatus::Draft,
                'company_id' => $company->id,
                'manager_id' => $row->manager_id,
                'created_by' => $actor->id,
                'service_ticket_id' => $row->id,
                'sales_contract_id' => $contract?->id,
                'language' => $row->language ?: (string) config('crm.default_locale'),
                'payment_terms_days' => $due['days'],
                'payment_terms_basis' => $due['basis'],
                'due_date' => $due['date'],
                'currency' => $row->currency ?: 'UZS',
            ]);

            foreach ($row->items()->where('is_billable', true)->orderBy('line_no')->get() as $index => $item) {
                $invoice->items()->create([
                    'line_no' => $index + 1,
                    'product_id' => $item->product_id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'unit' => $item->unit,
                    'qty' => $item->qty,
                    'unit_price' => $item->unit_price,
                    'discount_pct' => $item->discount_pct,
                    'vat_rate' => $item->vat_rate,
                    'line_total' => $item->line_total,
                    'vat_amount' => $item->vat_amount,
                    'service_ticket_item_id' => $item->id,
                ]);
            }

            $invoice->forceFill(DocumentTotals::header($invoice->items()->get()))->save();
            $this->history->record($invoice, null, ClientInvoiceStatus::Draft, $actor, $row->number, null, ['service_ticket' => $row->number]);

            return $invoice;
        });
    }

    /**
     * Save a draft (spec §3.2): due date (≥ today; marks it chosen by hand, so Issue keeps it), the ticked service
     * lines (locked ones always stay), the internal note. Goods lines never change (the signed delivery).
     *
     * @param  array{due_date?: ?string, services?: list<int|string>, notes?: ?string}  $input
     *
     * @throws TransitionNotAllowed
     */
    public function updateDraft(ClientInvoice $invoice, User $actor, array $input): ClientInvoice
    {
        Gate::forUser($actor)->authorize('update', $invoice);

        return DB::transaction(function () use ($invoice, $actor, $input): ClientInvoice {
            [, $order, , $row] = $this->lockInvoice($invoice, ClientInvoiceStatus::Draft);
            $changes = [];

            if (array_key_exists('due_date', $input)) {
                $due = self::date($input['due_date']);

                if ($due === null) {
                    throw new TransitionNotAllowed(__('invoices.errors.due_date_required'));
                }

                if ($due->lt(today())) {
                    throw new TransitionNotAllowed(__('invoices.errors.due_before_today'));
                }

                if (! $row->due_date?->isSameDay($due)) {
                    $row->forceFill(['due_date' => $due, 'due_date_manual' => true]);
                    $changes['due_date'] = $due->format('Y-m-d');
                }
            }

            if (array_key_exists('services', $input) && $order !== null) {
                $wanted = collect($input['services'])->map(fn ($id): int => (int) $id)->unique()->values()->all();

                if ($this->syncServices($row, $order, $wanted)) {
                    $changes['services'] = $wanted;
                }
            }

            if (array_key_exists('notes', $input)) {
                $notes = filled($input['notes']) ? mb_substr(trim((string) $input['notes']), 0, 2000) : null;

                if ($notes !== $row->notes) {
                    $row->notes = $notes;
                    $changes['notes'] = true;
                }
            }

            if ($changes === []) {
                return $row;
            }

            $this->refreshTotals($row);
            $this->history->event($row, ClientInvoiceStatus::Draft, DocumentHistoryEvent::InvoiceDraftSaved, $actor, null, null, $changes);

            return $row;
        });
    }

    /**
     * Delete a draft (soft): the delivery and its service lines are free to bill again; nothing was numbered or sent.
     * Logged on the invoice and on its order.
     */
    public function deleteDraft(ClientInvoice $invoice, User $actor): void
    {
        Gate::forUser($actor)->authorize('delete', $invoice);

        DB::transaction(function () use ($invoice, $actor): void {
            [, $order, $delivery, $row] = $this->lockInvoice($invoice, ClientInvoiceStatus::Draft);

            $row->items()->update(['billed_service_order_item_id' => null]);
            $this->history->event($row, ClientInvoiceStatus::Draft, DocumentHistoryEvent::Deleted, $actor);
            $row->delete();

            if ($order !== null) {
                $this->history->event($order, $order->status, DocumentHistoryEvent::InvoiceDraftDeleted, $actor, null, null, array_filter([
                    'invoice_id' => $row->id,
                    'delivery' => $delivery?->number,
                ]));
            }
        });
    }

    /**
     * What Issue would do now (the confirm dialog, spec §3.2): lines (incl. services the D3 lock adds), total, due date
     * and its basis, whether the client is blocked, and the signature the confirm is checked against.
     *
     * @return array{lines: int, total: float, due_date: string, days: int, basis: string, blocked: bool, zero: bool, signature: string, added_services: int}
     */
    public function issuePreview(ClientInvoice $invoice): array
    {
        $invoice->loadMissing(['items', 'order.items.product', 'company', 'delivery']);
        $added = $this->lockedServicesToAdd($invoice);
        $total = (float) $invoice->items->sum(fn ($item): float => (float) $item->line_total) + (float) $added->sum(fn (OrderItem $item): float => (float) $item->line_total);
        $due = $this->dueFor($invoice);
        $lines = $invoice->items->count() + $added->count();

        return [
            'lines' => $lines,
            'total' => $total,
            'due_date' => $due['date']->format('Y-m-d'),
            'days' => $due['days'],
            'basis' => $due['basis'],
            'blocked' => $invoice->company?->status === CompanyStatus::Blocked,
            'zero' => DocumentTotals::wholeSum($total) === 0.0,
            'added_services' => $added->count(),
            'signature' => md5($lines.'|'.DocumentTotals::wholeSum($total).'|'.$due['date']->format('Y-m-d')),
        ];
    }

    /**
     * draft → issued: the D3 lock adds still-unbilled services, the number is taken now, the due date is the one
     * chosen on the draft (refused when it is before today) or computed for today (D1), our bank details, terms and
     * contract are snapshotted, and the invoice is queued for 1C. A 0 total goes straight to paid (logged). Blocked
     * clients are allowed (money owed, not a new sale).
     *
     * @throws InvoiceChanged|TransitionNotAllowed
     */
    public function issue(ClientInvoice $invoice, User $actor, ?string $expectedSignature = null): ClientInvoice
    {
        Gate::forUser($actor)->authorize('issue', $invoice);

        return DB::transaction(function () use ($invoice, $actor, $expectedSignature): ClientInvoice {
            [, , , $row] = $this->lockInvoice($invoice, ClientInvoiceStatus::Draft);
            $row->load(['items', 'order.items.product', 'company', 'delivery']);

            if ($row->items->isEmpty()) {
                throw new TransitionNotAllowed(__('invoices.errors.no_lines'));
            }

            if ($row->due_date_manual && $row->due_date !== null && $row->due_date->lt(today())) {
                throw new TransitionNotAllowed(__('invoices.errors.due_before_today'));
            }

            $preview = $this->issuePreview($row);

            if ($expectedSignature !== null && ! hash_equals($preview['signature'], $expectedSignature)) {
                throw new InvoiceChanged(__('invoices.issue.changed'), $preview);
            }

            $added = $this->lockedServicesToAdd($row);

            if ($added->isNotEmpty()) {
                $this->appendServiceLines($row, $added);
                $this->refreshTotals($row);
            }

            $due = $this->dueFor($row);
            $now = now();
            $zero = DocumentTotals::wholeSum((float) $row->total) === 0.0;
            $status = $zero ? ClientInvoiceStatus::Paid : ClientInvoiceStatus::Issued;

            $row->forceFill([
                'number' => DocumentSequence::next('client_invoice', $now),
                'status' => $status,
                'issued_at' => $now,
                'issued_by' => $actor->id,
                'due_date' => $due['date'],
                'payment_terms_days' => $due['days'],
                'payment_terms_basis' => $due['basis'],
                'bank_details' => self::bankDetails(),
                'sales_contract_id' => $row->sales_contract_id ?? $row->order?->sales_contract_id,
            ])->save();

            $this->history->record($row, ClientInvoiceStatus::Draft, $status, $actor, null, null, array_filter([
                'zero_total' => $zero ?: null,
                'services_added' => $added->count() ?: null,
                'client_blocked' => $preview['blocked'] ?: null,
            ]));
            $this->oneC->markIssued($row);

            // S15a (review §2.2 #7): a zero total is paid at once, without passing through the allocations.
            if ($zero) {
                app(KpiDirty::class)->invoice($row, $actor, KpiTrigger::InvoiceIssued);
            }

            return $row;
        });
    }

    /**
     * issued / partially_paid / paid → cancelled: reason required, refused while any active allocation exists (remove
     * them on the payment first), frees the delivery and service lines, never sent to 1C (a queued push is dropped;
     * if 1C already has it, staff cancel it there by hand).
     *
     * @throws TransitionNotAllowed
     */
    public function cancel(ClientInvoice $invoice, User $actor, string $reason): ClientInvoice
    {
        Gate::forUser($actor)->authorize('cancel', $invoice);
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('crm.confirm.reason_required'));
        }

        return DB::transaction(function () use ($invoice, $actor, $reason): ClientInvoice {
            [, , , $row] = $this->lockInvoice($invoice, [...ClientInvoice::OPEN_STATUSES, ClientInvoiceStatus::Paid]);

            if (($blocked = self::allocationRefusal($row)) !== null) {
                throw new TransitionNotAllowed($blocked);
            }

            $from = $row->status;
            $row->items()->update(['billed_service_order_item_id' => null]);
            $row->forceFill([
                'status' => ClientInvoiceStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                // Never sent: a push still waiting is dropped; one 1C already has stays synced (manual cancel reminder).
                'sync_state' => filled($row->external_1c_id) ? $row->sync_state : null,
                'sync_next_attempt_at' => filled($row->external_1c_id) ? $row->sync_next_attempt_at : null,
            ])->save();

            $this->history->record($row, $from, ClientInvoiceStatus::Cancelled, $actor, mb_substr($reason, 0, 1000), null, array_filter([
                'cancel_in_1c' => filled($row->external_1c_id) ?: null,
            ]));
            // S15a (review §2.2 #8): a cancelled (zero-total paid) invoice may change what the KPI ledger counts.
            app(KpiDirty::class)->invoice($row, $actor, KpiTrigger::InvoiceCancelled, KpiCause::InvoiceCancelled, $reason);

            return $row;
        });
    }

    /**
     * "Remove the payment allocations first: PAY-… (10 000 000 soʻm)." or null when the invoice may be cancelled.
     */
    public static function allocationRefusal(ClientInvoice $invoice): ?string
    {
        $allocations = PaymentAllocation::query()->active()
            ->where('allocatable_type', $invoice->getMorphClass())->where('allocatable_id', $invoice->getKey())
            ->with('payment:id,number')->get();

        if ($allocations->isEmpty()) {
            return null;
        }

        return __('invoices.errors.cancel_has_allocations', [
            'payments' => $allocations->map(fn (PaymentAllocation $allocation): string => ($allocation->payment?->number ?? '—').' ('.OfferDocument::money($allocation->amount).' '.__('crm.documents.currency').')')->implode(', '),
        ]);
    }

    /**
     * The due date Issue would set now (D1): the draft's own when picked by hand, else issue day + terms.
     *
     * @return array{date: Carbon, days: int, basis: string}
     */
    private function dueFor(ClientInvoice $invoice): array
    {
        $computed = InvoiceBilling::dueDate($invoice->order, $invoice->company, today());

        if ($invoice->due_date_manual && $invoice->due_date !== null) {
            return ['date' => $invoice->due_date->copy(), 'days' => (int) today()->diffInDays($invoice->due_date), 'basis' => 'manual'];
        }

        return $computed;
    }

    /**
     * Unbilled service lines the D3 lock puts on this delivery invoice that it doesn't carry yet.
     *
     * @return Collection<int, OrderItem>
     */
    private function lockedServicesToAdd(ClientInvoice $invoice): Collection
    {
        if ($invoice->delivery === null || $invoice->order === null || ! $this->billing->locksServices($invoice->order, $invoice->delivery)) {
            return collect();
        }

        return $this->billing->unbilledServiceLines($invoice->order);
    }

    /**
     * Tick / untick service lines on a draft. Allowed: the ones it carries and the order's unbilled ones; locked ones
     * (service invoices, D3) always stay. Returns whether anything changed.
     *
     * @param  list<int>  $wanted  order_items.id
     */
    private function syncServices(ClientInvoice $invoice, Order $order, array $wanted): bool
    {
        $order->load('items.product');
        $current = $invoice->items()->whereNotNull('billed_service_order_item_id')->pluck('billed_service_order_item_id')->map(fn ($id): int => (int) $id)->all();
        $locked = $invoice->delivery_id === null || ($invoice->delivery !== null && $this->billing->locksServices($order, $invoice->delivery));

        if ($locked) {
            return false;
        }

        $available = $this->billing->unbilledServiceLines($order)->keyBy('id');
        $remove = array_diff($current, $wanted);
        $add = array_values(array_diff($wanted, $current));

        foreach ($add as $id) {
            if (! $available->has($id)) {
                throw new TransitionNotAllowed(__('invoices.errors.service_taken'));
            }
        }

        if ($remove === [] && $add === []) {
            return false;
        }

        $invoice->items()->whereIn('billed_service_order_item_id', $remove)->delete();
        $this->appendServiceLines($invoice, $available->only($add)->values());

        return true;
    }

    /**
     * @param  Collection<int, DeliveryItem>  $goods
     * @param  Collection<int, OrderItem>  $services
     */
    private function writeLines(ClientInvoice $invoice, Collection $goods, Collection $services): void
    {
        foreach ($goods as $deliveryItem) {
            $orderItem = $deliveryItem->orderItem;
            $invoice->items()->create([
                ...self::snapshot($orderItem),
                'line_no' => 0,
                'qty' => $deliveryItem->qty_accepted,
                'line_total' => $deliveryItem->line_total,
                'vat_amount' => $deliveryItem->vat_amount,
                'order_item_id' => $orderItem->id,
                'delivery_item_id' => $deliveryItem->id,
            ]);
        }

        $this->appendServiceLines($invoice, $services);
        $this->refreshTotals($invoice);
    }

    /**
     * @param  Collection<int, OrderItem>  $services
     */
    private function appendServiceLines(ClientInvoice $invoice, Collection $services): void
    {
        foreach ($services as $item) {
            try {
                $invoice->items()->create([
                    ...self::snapshot($item),
                    'line_no' => 0,
                    'qty' => $item->qty,
                    'line_total' => $item->line_total,
                    'vat_amount' => $item->vat_amount,
                    'order_item_id' => $item->id,
                    'billed_service_order_item_id' => $item->id,
                ]);
            } catch (Throwable $exception) {
                if (ClientInvoiceItem::query()->where('billed_service_order_item_id', $item->id)->exists()) {
                    throw new TransitionNotAllowed(__('invoices.errors.service_taken'));
                }

                throw $exception;
            }
        }
    }

    /**
     * Renumber (goods first in order-line order, then services) and recompute the header totals.
     */
    private function refreshTotals(ClientInvoice $invoice): void
    {
        $items = $invoice->items()->with('orderItem:id,line_no')->get()
            ->sortBy(fn (ClientInvoiceItem $item): string => ($item->isService() ? '1' : '0').str_pad((string) ($item->orderItem?->line_no ?? 0), 6, '0', STR_PAD_LEFT))
            ->values();

        foreach ($items as $index => $item) {
            if ((int) $item->line_no !== $index + 1) {
                $item->update(['line_no' => $index + 1]);
            }
        }

        $invoice->forceFill(DocumentTotals::header($items))->save();
        $invoice->unsetRelation('items');
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(OrderItem $item): array
    {
        return [
            'product_id' => $item->product_id,
            'sku' => $item->sku,
            'name' => $item->name,
            'unit' => $item->unit,
            'unit_price' => $item->unit_price,
            'discount_pct' => $item->discount_pct,
            'vat_rate' => $item->vat_rate,
        ];
    }

    private function newDraft(Company $company, Order $order, User $actor, ?Delivery $delivery): ClientInvoice
    {
        $due = InvoiceBilling::dueDate($order, $company, today());

        $invoice = ClientInvoice::query()->create([
            'status' => ClientInvoiceStatus::Draft,
            'company_id' => $company->id,
            'manager_id' => $order->manager_id,
            'created_by' => $actor->id,
            'order_id' => $order->id,
            'delivery_id' => $delivery?->id,
            'sales_contract_id' => $order->sales_contract_id,
            'language' => $order->language ?: 'uz',
            'payment_terms_days' => $due['days'],
            'payment_terms_basis' => $due['basis'],
            'due_date' => $due['date'],
            'currency' => $order->currency ?: 'UZS',
        ]);

        $this->history->record($invoice, null, ClientInvoiceStatus::Draft, $actor, $delivery?->number ?? $order->number, null, array_filter([
            'delivery' => $delivery?->number,
            'order' => $order->number,
        ]));

        return $invoice;
    }

    private function refuseIfBilled(Delivery $delivery): void
    {
        $existing = ClientInvoice::query()->where('delivery_id', $delivery->id)->active()->first();

        if ($existing !== null) {
            throw new DeliveryAlreadyBilled(__('invoices.errors.delivery_billed', ['delivery' => $delivery->number, 'number' => $existing->displayNumber()]), $existing);
        }
    }

    /**
     * Lock company → order (→ delivery), the S11 lock order. Archived companies included (an archived client's
     * invoice can still be cancelled).
     *
     * @return array{0: Company, 1: Order, 2: ?Delivery}
     */
    private function lockChain(string $orderId, ?string $deliveryId = null): array
    {
        $companyId = Order::query()->whereKey($orderId)->value('company_id');
        $company = $companyId === null ? null : Company::withTrashed()->whereKey($companyId)->lockForUpdate()->first();
        $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();

        if ($company === null || $order === null) {
            throw new TransitionNotAllowed(__('orders.errors.gone'));
        }

        if (! in_array($order->status, [OrderStatus::Accepted, OrderStatus::Delivered], true)) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $order->status->label()]));
        }

        $delivery = $deliveryId === null ? null : Delivery::query()->whereKey($deliveryId)->where('order_id', $order->id)->lockForUpdate()->first();

        return [$company, $order, $delivery];
    }

    /**
     * Lock company → order → delivery → invoice and check the invoice's status inside the lock.
     *
     * @param  ClientInvoiceStatus|array<int, ClientInvoiceStatus>  $expected
     * @return array{0: ?Company, 1: ?Order, 2: ?Delivery, 3: ClientInvoice}
     */
    private function lockInvoice(ClientInvoice $invoice, ClientInvoiceStatus|array $expected): array
    {
        $company = Company::withTrashed()->whereKey($invoice->company_id)->lockForUpdate()->first();
        $order = $invoice->order_id === null ? null : Order::query()->whereKey($invoice->order_id)->lockForUpdate()->first();
        $delivery = $invoice->delivery_id === null ? null : Delivery::query()->whereKey($invoice->delivery_id)->lockForUpdate()->first();
        // S14: a service-ticket invoice locks company → ticket → invoice (review §5).
        if ($invoice->service_ticket_id !== null) {
            ServiceTicket::query()->whereKey($invoice->service_ticket_id)->lockForUpdate()->first();
        }

        $row = ClientInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

        if ($row === null) {
            throw new TransitionNotAllowed(__('invoices.errors.gone'));
        }

        if (! in_array($row->status, is_array($expected) ? $expected : [$expected], true)) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $row->status->label()]));
        }

        if ($order !== null) {
            $row->setRelation('order', $order);
        }

        if ($delivery !== null) {
            $row->setRelation('delivery', $delivery);
        }

        return [$company, $order, $delivery, $row];
    }

    /**
     * Our legal and bank details at issue (printed on the invoice; a later Company details change never rewrites it).
     *
     * @return array<string, ?string>
     */
    private static function bankDetails(): array
    {
        $company = CompanyDetails::current();

        return collect(['legal_name', 'tax_id', 'vat_code', 'address', 'phone', 'bank_name', 'bank_mfo', 'bank_account', 'director_name'])
            ->mapWithKeys(fn (string $field): array => [$field => $company->get($field)])->all();
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }
}
