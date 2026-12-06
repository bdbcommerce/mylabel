<?php

namespace App\Services\Documents;

use App\Enums\AddressType;
use App\Enums\ContractType;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OrderStatus;
use App\Enums\PriceSource;
use App\Enums\ProductKind;
use App\Enums\ReservationStatus;
use App\Enums\StatusChangeSource;
use App\Enums\SyncState;
use App\Jobs\NotifyFinanceOfCreditApproval;
use App\Jobs\NotifyRequesterOfCreditOverride;
use App\Models\ClientInvoiceItem;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Payments\CreditPosition;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\StockAvailability;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * The only writer of orders.status (spec 2026-10-17-offers-orders-workflow.md §1.2/§1.3/§5, user decisions
 * 2026-10-21): new → accepted → delivered, or new/accepted → cancelled (reason required). An order is created from
 * an accepted offer or directly (two steps, like offers); both assign its sales contract (SalesContracts). Lines are
 * edited only while new. Accepting reserves every goods line in full in the default warehouse and flags the lines
 * stock can't cover (backorder: a flag only). Cancelling releases the reservations and is never sent to 1C.
 * From S10 an order with goods reaches delivered only through its deliveries (DeliveryWorkflow, OrderFulfilment);
 * an accepted order's quantities can only be reduced (reduceLines / closeRemaining), and a service-only order is
 * finished with complete(). Every change runs in a transaction, locks the order row, re-checks the status inside
 * the lock and writes one status-history row. Authorization is the caller's job (OrderPolicy), except for the S10
 * methods, which authorise themselves.
 */
class OrderWorkflow
{
    /** "Ask finance to approve" at most once per this many minutes per order (spec §3.10). */
    public const CREDIT_REQUEST_COOLDOWN = 30;

    public function __construct(
        private StatusRecorder $history,
        private SalesLineBuilder $lines,
        private PriceResolver $prices,
        private SalesContracts $contracts,
        private StockAvailability $stock,
        private OrderReservations $reservations,
        private OrderFulfilment $fulfilment,
    ) {}

    /**
     * Create the 'new' order for an offer that was just accepted. Runs inside the caller's transaction (the offer
     * row is already locked): lines are copied exactly, prices are not re-resolved, the order keeps the offer's
     * manager, author, price type and language, and gets its sales contract. $actor is null when the client accepted
     * through the customer link: the history row then carries source customer_link and the customer's name/phone.
     *
     * @param  array<string, mixed>|null  $meta
     */
    public function createFromOffer(Offer $offer, ?User $actor, StatusChangeSource $source = StatusChangeSource::User, ?array $meta = null): Order
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('An order is created from an offer only inside the acceptance transaction.');
        }

        $offer->loadMissing('items', 'company');
        $company = $offer->company;
        // A client whose card has no contract type yet can't be asked here (the client may be accepting through
        // the link): the order gets a per-order contract, and the card stays unset.
        ['contract' => $contract, 'issued' => $issued] = $this->contracts->assign($company, $actor, fallback: ContractType::PerOrder);

        $order = Order::create([
            'status' => OrderStatus::New,
            'offer_id' => $offer->id,
            'company_id' => $offer->company_id,
            'manager_id' => $offer->manager_id,
            'created_by' => $offer->created_by,
            'contact_user_id' => $offer->contact_user_id,
            'price_agreement_id' => $offer->price_agreement_id,
            'price_type_id' => $offer->price_type_id,
            'language' => $offer->language ?: 'uz',
            'sales_contract_id' => $contract->id,
            'currency' => $offer->currency,
            'notes' => $offer->notes,
            'payment_terms_days' => $company->payment_terms_days,
            'delivery_address_id' => self::defaultDeliveryAddressId($company),
            'number' => DocumentSequence::next('order'),
        ]);

        foreach ($offer->items as $item) {
            $order->items()->create([
                'line_no' => $item->line_no,
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => $item->unit,
                'qty' => $item->qty,
                'unit_price' => $item->unit_price,
                'list_unit_price' => $item->list_unit_price,
                'discount_pct' => $item->discount_pct,
                'vat_rate' => $item->vat_rate,
                'line_total' => $item->line_total,
                'vat_amount' => $item->vat_amount,
                'price_source' => $item->price_source,
                'offer_item_id' => $item->id,
                // The accepted price, kept on every later save of the new order (user 2026-11-27).
                'offer_unit_price' => $item->unit_price,
            ]);
        }

        $totals = DocumentTotals::header($order->items()->get());

        if ($totals['total'] !== (float) $offer->total || $totals['vat_total'] !== (float) $offer->vat_total) {
            throw new LogicException("Order totals differ from offer {$offer->number}.");
        }

        $order->update($totals);

        // The comment names the source offer, so the order's timeline shows where it came from.
        $this->history->record($order, null, OrderStatus::New, $actor, $offer->number, $actor === null ? $source : null,
            [...($meta ?? []), ...self::contractMeta($contract->number, $issued)]);

        return $order;
    }

    /**
     * Step 1 "Continue to lines" of a new order: the numbered 'new' order with no lines yet, and its sales contract.
     * A client card without a contract type gets the one chosen in step 1 (header contract_type) saved to it.
     *
     * @param  array{company_id: int, contact_user_id?: ?int, price_type_id?: ?int, language?: ?string, payment_terms_days?: ?int, delivery_address_id?: ?int, notes?: ?string, contract_type?: ?string}  $header
     */
    public function createDirect(User $actor, array $header): Order
    {
        return DB::transaction(function () use ($actor, $header): Order {
            $company = $this->activeClient($header['company_id']);

            if ($company->contract_type === null) {
                $type = ContractType::tryFrom((string) ($header['contract_type'] ?? ''));

                if ($type === null) {
                    throw new TransitionNotAllowed(__('orders.errors.contract_type_missing'));
                }

                $company->update(['contract_type' => $type]);
            }

            $contactId = array_key_exists('contact_user_id', $header) ? $this->contactFor($company, $header['contact_user_id']) : $company->recipientContact()?->id;
            ['contract' => $contract, 'issued' => $issued] = $this->contracts->assign($company, $actor);

            $order = Order::create([
                'status' => OrderStatus::New,
                'company_id' => $company->id,
                'manager_id' => $company->manager_id ?? $actor->id,
                'created_by' => $actor->id,
                'contact_user_id' => $contactId,
                'price_agreement_id' => $this->prices->activeAgreement($company)?->id,
                'price_type_id' => $this->priceTypeFor($company, $header['price_type_id'] ?? null),
                'language' => $this->languageFor($header['language'] ?? null, $contactId),
                'payment_terms_days' => array_key_exists('payment_terms_days', $header) ? self::paymentTerms($header['payment_terms_days']) : $company->payment_terms_days,
                'delivery_address_id' => array_key_exists('delivery_address_id', $header) ? $this->addressFor($company, $header['delivery_address_id']) : self::defaultDeliveryAddressId($company),
                'sales_contract_id' => $contract->id,
                'currency' => 'UZS',
                'notes' => filled($header['notes'] ?? null) ? trim((string) $header['notes']) : null,
                'number' => DocumentSequence::next('order'),
            ]);

            $this->history->record($order, null, OrderStatus::New, $actor, null, null, self::contractMeta($contract->number, $issued));

            return $order;
        });
    }

    /**
     * Save a 'new' order's header and lines. The client never changes (its contract was issued to it). Non-manual
     * prices are re-resolved with the order's price type, except on lines copied from the accepted offer, which keep
     * the offer's price (buildLines(), user 2026-11-27); unchanged lines are left alone.
     *
     * @param  array{contact_user_id?: ?int, price_type_id?: ?int, language?: ?string, payment_terms_days?: ?int, delivery_address_id?: ?int, notes?: ?string}  $header
     * @param  list<array<string, mixed>>  $lines  see SalesLineBuilder::build()
     */
    public function update(Order $order, User $actor, array $header, array $lines): Order
    {
        return DB::transaction(function () use ($order, $header, $lines): Order {
            $locked = $this->lock($order, OrderStatus::New);
            $company = Company::withTrashed()->findOrFail($locked->company_id);
            $contactId = $this->contactFor($company, $header['contact_user_id'] ?? null);

            $locked->fill([
                // The agreement in force today (S8): re-checked on every save, like a draft offer's.
                'price_agreement_id' => $this->prices->activeAgreement($company)?->id,
                'contact_user_id' => $contactId,
                'price_type_id' => $this->priceTypeFor($company, $header['price_type_id'] ?? $locked->price_type_id),
                'language' => $this->languageFor($header['language'] ?? $locked->language, $contactId),
                'payment_terms_days' => array_key_exists('payment_terms_days', $header) ? self::paymentTerms($header['payment_terms_days']) : $locked->payment_terms_days,
                'delivery_address_id' => array_key_exists('delivery_address_id', $header) ? $this->addressFor($company, $header['delivery_address_id']) : $locked->delivery_address_id,
                'notes' => filled($header['notes'] ?? null) ? trim((string) $header['notes']) : null,
            ])->save();

            $existing = $locked->items()->orderBy('line_no')->get()->keyBy('id');
            $built = $this->buildLines($company, $lines, $existing, $locked->price_type_id);

            if (! self::sameLines($existing->values()->all(), $built)) {
                $locked->items()->delete();

                foreach ($built as $line) {
                    $locked->items()->create($line);
                }

                $locked->update(DocumentTotals::header($built));
            }

            $locked->touch();

            return $locked;
        });
    }

    /**
     * What accepting would reserve right now, per line: goods lines reserve their full qty in the default warehouse
     * and are short when (1C on hand − active reservations, earlier lines of this order included) can't cover them;
     * services reserve nothing. The signature changes only when the short lines change.
     *
     * @return array{warehouse: ?array{id: int, code: string, name: string}, reserved: int, short: int, services: int, missing: int, lines: list<array{line_no: int, name: string, unit: string, qty: float, available: float, short: float, kind: string}>, signature: string}
     */
    public function stockPreview(Order $order): array
    {
        $order->loadMissing('items.product');
        $warehouseId = $this->stock->defaultWarehouseId();
        $warehouse = $warehouseId === null ? null : Warehouse::find($warehouseId);
        $goodsIds = $order->items->filter(fn (OrderItem $item): bool => self::isGoods($item))->pluck('product_id')->unique()->values()->all();
        $remaining = $warehouse === null ? [] : $this->stock->forProducts($goodsIds);

        $lines = [];
        $counts = ['reserved' => 0, 'short' => 0, 'services' => 0, 'missing' => 0];

        foreach ($order->items as $item) {
            $qty = (float) $item->qty;
            $kind = match (true) {
                $item->product_id === null || $item->product === null => 'missing',
                $item->product->kind === ProductKind::Service => 'service',
                default => 'goods',
            };
            $available = 0.0;
            $short = 0.0;

            if ($kind === 'goods') {
                $available = (float) ($remaining[$item->product_id] ?? 0);
                $short = $available >= $qty ? 0.0 : round($qty - max($available, 0.0), 3);
                $remaining[$item->product_id] = $available - $qty;
                $counts[$short > 0 ? 'short' : 'reserved']++;
            } else {
                $counts[$kind === 'service' ? 'services' : 'missing']++;
            }

            $lines[] = ['line_no' => (int) $item->line_no, 'name' => $item->name, 'unit' => $item->unit, 'qty' => $qty, 'available' => $available, 'short' => $short, 'kind' => $kind];
        }

        $shortMap = collect($lines)->where('short', '>', 0)->mapWithKeys(fn (array $line): array => [$line['line_no'] => $line['short']])->all();

        return [
            'warehouse' => $warehouse === null ? null : ['id' => $warehouse->id, 'code' => $warehouse->code, 'name' => $warehouse->name],
            ...$counts,
            'lines' => $lines,
            'signature' => sha1((string) json_encode($shortMap)),
        ];
    }

    /**
     * new → accepted. Re-checks stock under lock: when $expectedSignature is given and the short lines differ from
     * what the user confirmed, nothing happens and StockChanged carries the new numbers. S11 Part C: the client's
     * credit block (CreditPosition::check(), review §4) is checked under the company lock, taken before the order so
     * two orders of one client can never both pass; blocked = CreditBlocked (with $changed when the dialog's
     * $expectedCreditSignature is out of date). Blocks everyone who accepts; "Accept anyway" is acceptOverCredit().
     */
    public function accept(Order $order, User $actor, ?string $expectedSignature = null, ?string $expectedCreditSignature = null): Order
    {
        return DB::transaction(fn (): Order => $this->performAccept($order, $actor, $expectedSignature, $expectedCreditSignature, null));
    }

    /**
     * "Accept anyway" (S11 Part C, review §7, D4): admin / finance (OrderPolicy::acceptOverCredit) accept a blocked
     * order with a required reason. The full accept runs (stock, active client); only the credit check is skipped,
     * after it is re-run under the lock: no longer blocked = refused ("ordinary accept is possible"); figures changed
     * since the dialog = refused with the new numbers. Records orders.credit_override_by/_at, the reason on the
     * accept row and a credit_override history event (exposure, limit, overdue; self_override for a sole admin on
     * their own order). Tells the person who asked finance, if anyone did (Q9).
     *
     * @throws CreditBlocked|StockChanged|TransitionNotAllowed
     */
    public function acceptOverCredit(Order $order, User $actor, string $reason, ?string $expectedSignature = null, ?string $expectedCreditSignature = null): Order
    {
        Gate::forUser($actor)->authorize('acceptOverCredit', $order);
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('crm.confirm.reason_required'));
        }

        return DB::transaction(fn (): Order => $this->performAccept($order, $actor, $expectedSignature, $expectedCreditSignature, mb_substr($reason, 0, 1000)));
    }

    /**
     * "Ask finance to approve" (S11 Part C, Q10): by anyone who may accept the blocked order; an optional comment; at
     * most once per 30 minutes per order (orders.credit_approval_requested_at). History event
     * credit_approval_requested (actor, the check's numbers, comment, recipients) and a Telegram notice to finance and
     * admins with Telegram (NotifyFinanceOfCreditApproval, ids only).
     *
     * @return int how many staff were notified (0: nobody has Telegram; the request is still recorded)
     *
     * @throws TransitionNotAllowed
     */
    public function requestCreditApproval(Order $order, User $actor, ?string $comment = null): int
    {
        Gate::forUser($actor)->authorize('accept', $order);
        $comment = filled($comment) ? mb_substr(trim((string) $comment), 0, 500) : null;

        return DB::transaction(function () use ($order, $actor, $comment): int {
            [$company, $locked] = $this->lockForAccept($order);
            $check = CreditPosition::check($company, $locked);

            if (! $check['blocked']) {
                throw new TransitionNotAllowed(__('credit.errors.not_blocked'));
            }

            $next = $locked->credit_approval_requested_at?->copy()->addMinutes(self::CREDIT_REQUEST_COOLDOWN);

            if ($next !== null && $next->isFuture()) {
                throw new TransitionNotAllowed(__('credit.ask.already', [
                    'time' => $locked->credit_approval_requested_at->copy()->setTimezone(config('app.timezone'))->format('H:i'),
                    'next' => $next->copy()->setTimezone(config('app.timezone'))->format('H:i'),
                ]));
            }

            $recipients = NotifyFinanceOfCreditApproval::recipients();
            $locked->forceFill(['credit_approval_requested_at' => now()])->save();
            $entry = $this->history->event($locked, OrderStatus::New, DocumentHistoryEvent::CreditApprovalRequested, $actor, $comment, null, [
                ...CreditPosition::meta($check),
                'recipients' => $recipients->count(),
            ]);

            if ($recipients->isNotEmpty()) {
                NotifyFinanceOfCreditApproval::dispatch($locked->id, $entry->id)->afterCommit();
            }

            return $recipients->count();
        });
    }

    /**
     * D4: the order's creator or manager may not override their own block, except a sole admin (logged self_override).
     */
    public static function isSelfOverride(Order $order, User $user): bool
    {
        return (int) $order->created_by === $user->id || (int) $order->manager_id === $user->id;
    }

    public static function isSoleAdmin(User $user): bool
    {
        return $user->hasRole('admin') && User::role('admin')->count() === 1;
    }

    /**
     * Lock the company, then the order (S11 review §4.3: company → order → products everywhere).
     *
     * @return array{0: Company, 1: Order}
     */
    private function lockForAccept(Order $order): array
    {
        $companyId = Order::query()->whereKey($order->getKey())->value('company_id');
        $company = $companyId === null ? null : Company::withTrashed()->whereKey($companyId)->lockForUpdate()->first();
        $locked = $this->lock($order, OrderStatus::New);

        if ($company === null) {
            throw new TransitionNotAllowed(__('crm.offers.errors.client_inactive'));
        }

        return [$company, $locked];
    }

    private function performAccept(Order $order, User $actor, ?string $expectedSignature, ?string $expectedCreditSignature, ?string $overrideReason): Order
    {
        [$creditCompany, $locked] = $this->lockForAccept($order);

        $locked->load('items.product');

        if ($locked->items->isEmpty()) {
            throw new TransitionNotAllowed(__('orders.errors.no_lines'));
        }

        if ($locked->items->contains(fn (OrderItem $item): bool => (float) $item->qty <= 0)) {
            throw new TransitionNotAllowed(__('crm.offers.errors.bad_qty'));
        }

        if ($locked->items->contains(fn (OrderItem $item): bool => $item->product_id === null || $item->product === null)) {
            throw new TransitionNotAllowed(__('orders.errors.line_without_product'));
        }

        // User 2026-12-06: no line without a price (0 not typed by hand); "Accept anyway" runs here too.
        if (($unpriced = UnpricedLines::count($locked->items)) > 0) {
            throw new TransitionNotAllowed(UnpricedLines::orderMessage($unpriced));
        }

        $company = Company::withTrashed()->find($locked->company_id);

        if ($company === null || ! $company->isActiveClient()) {
            throw new TransitionNotAllowed(__('crm.offers.errors.client_inactive'));
        }

        $warehouseId = $this->stock->defaultWarehouseId();

        if ($warehouseId === null) {
            throw new TransitionNotAllowed(__('orders.errors.no_warehouse'));
        }

        // Serialize every acceptance touching these products (stock_balances is 1C's to write, so lock products).
        $goodsIds = $locked->items->filter(fn (OrderItem $item): bool => self::isGoods($item))->pluck('product_id')->unique()->sort()->values()->all();
        Product::withTrashed()->whereIn('id', $goodsIds)->orderBy('id')->lockForUpdate()->get(['id']);

        $credit = CreditPosition::check($creditCompany, $locked);
        $creditChanged = $expectedCreditSignature !== null && ! hash_equals($expectedCreditSignature, $credit['signature']);

        if ($overrideReason === null && $credit['blocked']) {
            throw new CreditBlocked(__($creditChanged ? 'credit.errors.changed' : 'credit.errors.blocked'), $credit, $creditChanged);
        }

        if ($overrideReason !== null && ! $credit['blocked']) {
            throw new CreditBlocked(__('credit.errors.no_longer_blocked'), $credit, true);
        }

        if ($overrideReason !== null && $creditChanged) {
            throw new CreditBlocked(__('credit.errors.changed'), $credit, true);
        }

        $preview = $this->stockPreview($locked);

        if ($expectedSignature !== null && ! hash_equals($expectedSignature, $preview['signature'])) {
            throw new StockChanged(self::stockChangedMessage($preview), $preview);
        }

        $byLine = collect($preview['lines'])->keyBy('line_no');

        foreach ($locked->items as $item) {
            $line = $byLine->get((int) $item->line_no);

            if ($line['kind'] !== 'goods') {
                $item->update(['is_backorder' => false]);

                continue;
            }

            $item->reservations()->create([
                'product_id' => $item->product_id,
                'warehouse_id' => $warehouseId,
                'qty' => $item->qty,
                'status' => ReservationStatus::Active,
                'created_by' => $actor->id,
            ]);
            $item->update(['is_backorder' => $line['short'] > 0]);
        }

        $selfOverride = $overrideReason !== null && self::isSelfOverride($locked, $actor);
        $locked->fill([
            ...DocumentTotals::header($locked->items),
            'status' => OrderStatus::Accepted,
            'sync_state' => SyncState::Pending,
            ...($overrideReason === null ? [] : ['credit_override_by' => $actor->id, 'credit_override_at' => now()]),
        ])->save();
        $this->history->record($locked, OrderStatus::New, OrderStatus::Accepted, $actor, $overrideReason, null, array_filter([
            'reserved' => $preview['reserved'] + $preview['short'],
            'short' => $preview['short'],
            'services' => $preview['services'],
            'warehouse' => $preview['warehouse']['code'] ?? null,
            'credit_override' => $overrideReason !== null ?: null,
        ], fn (mixed $value): bool => $value !== null));

        if ($overrideReason !== null) {
            $this->history->event($locked, OrderStatus::Accepted, DocumentHistoryEvent::CreditOverride, $actor, $overrideReason, null, array_filter([
                ...CreditPosition::meta($credit),
                'self_override' => $selfOverride ?: null,
            ], fn (mixed $value): bool => $value !== null));

            // Q9: whoever asked finance hears that it was accepted.
            $requestId = $locked->statusHistory()->where('event', DocumentHistoryEvent::CreditApprovalRequested)->latest('id')->value('id');

            if ($requestId !== null) {
                NotifyRequesterOfCreditOverride::dispatch($locked->id, (int) $requestId)->afterCommit();
            }
        }

        return $locked;
    }

    /**
     * new|accepted → cancelled, with a required reason. Refused while a delivery or client invoice exists. Active
     * reservations are released. Cancelling is never sent to 1C (user, 2026-10-21): when 1C already has the order,
     * the history row says so and the order page reminds staff to cancel it in 1C by hand.
     */
    public function cancel(Order $order, User $actor, string $reason): Order
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('orders.errors.reason_required'));
        }

        return DB::transaction(function () use ($order, $actor, $reason): Order {
            $locked = $this->lock($order, [OrderStatus::New, OrderStatus::Accepted]);

            if (($blocked = $locked->cancelBlockedReason()) !== null) {
                throw new TransitionNotAllowed($blocked);
            }

            $released = $this->closeReservations($locked, ReservationStatus::Released);
            $inOneC = filled($locked->external_1c_id);
            $from = $locked->status;

            $locked->fill([
                'status' => OrderStatus::Cancelled,
                // Not in 1C yet: it never will be, so it isn't "waiting" any more.
                'sync_state' => $inOneC ? $locked->sync_state : null,
            ])->save();

            $this->history->record($locked, $from, OrderStatus::Cancelled, $actor, mb_substr($reason, 0, 1000), null, array_filter([
                'released' => $released,
                'cancel_in_1c' => $inOneC ?: null,
                'external_1c_number' => $inOneC ? $locked->external_1c_number : null,
            ], fn (mixed $value): bool => $value !== null));

            return $locked;
        });
    }

    /**
     * accepted → delivered for an order with no goods lines ("Mark as completed", S10 decision 8): services and SaaS
     * are never shipped. Pushed to 1C as a status change, which for such an order stays 1C's trigger (F11).
     */
    public function complete(Order $order, User $actor): Order
    {
        Gate::forUser($actor)->authorize('complete', $order);

        return DB::transaction(function () use ($order, $actor): Order {
            $locked = $this->lock($order, OrderStatus::Accepted);

            if (! $locked->isServiceOnly()) {
                throw new TransitionNotAllowed(__('orders.errors.has_goods'));
            }

            OrderFulfilment::markDelivered($locked);
            $this->history->record($locked, OrderStatus::Accepted, OrderStatus::Delivered, $actor, null, null, ['service_only' => true]);

            return $locked;
        });
    }

    /**
     * "Reduce quantity" on lines of an accepted order (S10 decision 9, F3), $quantities = new qty per order_items.id.
     * Each new qty is below the current one and at least accepted + on pending deliveries (so 0 only when nothing
     * was accepted); never re-priced: line_total / VAT recomputed with DocumentTotals (a line reduced to exactly
     * what was accepted takes the sum of its shipments, so they keep adding up, F12). The reduced qty of a goods
     * line's reservation is released. Reason required; history lines_changed; the order is queued for 1C; may
     * finish the order (F2). Allowed before any delivery; reducing every goods line to 0 is refused (cancel instead).
     *
     * @param  array<int, float|int|string>  $quantities
     */
    public function reduceLines(Order $order, User $actor, array $quantities, string $reason): Order
    {
        Gate::forUser($actor)->authorize('reduceLines', $order);
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('orders.errors.reason_required'));
        }

        if ($quantities === []) {
            throw new TransitionNotAllowed(__('orders.errors.reduce_nothing'));
        }

        return DB::transaction(fn (): Order => $this->applyReduction($order, $actor, $reason, fn (Order $locked): array => $quantities));
    }

    /**
     * "Close remaining": every goods line reduced to accepted + on pending deliveries (services are left alone:
     * they count as done with the goods, F4). Refused until something was accepted. Same rules and effects as reduceLines().
     */
    public function closeRemaining(Order $order, User $actor, string $reason): Order
    {
        Gate::forUser($actor)->authorize('reduceLines', $order);
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('orders.errors.reason_required'));
        }

        return DB::transaction(fn (): Order => $this->applyReduction($order, $actor, $reason, function (Order $locked): array {
            $targets = [];
            $lines = $locked->lineQuantities();

            // Refused until something was accepted (user, 2026-11-11): before that, Cancel is the path.
            if (collect($lines)->every(fn (array $line): bool => ! $line['goods'] || Quantity::milli($line['accepted']) === 0)) {
                throw new TransitionNotAllowed(__('orders.errors.close_nothing_accepted'));
            }

            foreach ($lines as $itemId => $line) {
                $floor = Quantity::milli($line['accepted']) + Quantity::milli($line['pending']);

                if ($line['goods'] && $floor < Quantity::milli($line['ordered'])) {
                    $targets[$itemId] = Quantity::fromMilli($floor);
                }
            }

            if ($targets === []) {
                throw new TransitionNotAllowed(__('orders.errors.reduce_nothing'));
            }

            return $targets;
        }));
    }

    /**
     * @param  callable(Order): array<int, float|int|string>  $targets
     */
    private function applyReduction(Order $order, User $actor, string $reason, callable $targets): Order
    {
        $locked = $this->lock($order, OrderStatus::Accepted);
        $items = OrderItem::query()->where('order_id', $locked->id)->orderBy('id')->lockForUpdate()->get()->sortBy('line_no')->values();
        $items->load('product');
        $locked->setRelation('items', $items);

        $quantities = $locked->lineQuantities();
        $changes = [];
        // S11 review E1: a service line on a draft or issued-or-later invoice is billed in full, so it can't go lower.
        $billedServices = ClientInvoiceItem::query()->whereIn('billed_service_order_item_id', $items->pluck('id'))
            ->with('clientInvoice:id,number,status')->get()->keyBy('billed_service_order_item_id');

        foreach ($targets($locked) as $itemId => $newQty) {
            $item = $items->firstWhere('id', (int) $itemId);

            if ($item === null) {
                throw new TransitionNotAllowed(__('orders.errors.reduce_unknown_line'));
            }

            $line = $quantities[$item->id];

            if (! $item->isGoods() && $billedServices->has($item->id)) {
                throw new TransitionNotAllowed(__('orders.errors.reduce_service_invoiced', [
                    'line' => $item->line_no,
                    'number' => $billedServices[$item->id]->clientInvoice?->displayNumber() ?? '—',
                ]));
            }

            if (! is_numeric($newQty) || (float) $newQty < 0 || ! Quantity::fitsUnit($newQty, $item->unit)) {
                throw new TransitionNotAllowed(__('orders.errors.reduce_bad_qty', ['line' => $item->line_no]));
            }

            $new = Quantity::milli($newQty);
            $old = Quantity::milli($item->qty);
            $floor = Quantity::milli($line['accepted']) + Quantity::milli($line['pending']);

            if ($new >= $old) {
                throw new TransitionNotAllowed(__('orders.errors.reduce_not_lower', ['line' => $item->line_no]));
            }

            if ($new < $floor) {
                throw new TransitionNotAllowed(__('orders.errors.reduce_below_floor', ['line' => $item->line_no, 'min' => OfferDocument::quantity(Quantity::fromMilli($floor)), 'unit' => $item->unit]));
            }

            $changes[$item->id] = ['item' => $item, 'old' => $old, 'new' => $new, 'accepted' => Quantity::milli($line['accepted']), 'pending' => Quantity::milli($line['pending'])];
        }

        // Every goods line (every line, for a service-only order) at 0 = nothing left to sell: that is Cancel
        // (user, 2026-11-11). Reducing before any delivery is otherwise fine.
        $counted = $items->contains(fn (OrderItem $item): bool => $item->isGoods()) ? $items->filter(fn (OrderItem $item): bool => $item->isGoods()) : $items;
        $allZero = $counted->every(fn (OrderItem $item): bool => (isset($changes[$item->id]) ? $changes[$item->id]['new'] : Quantity::milli($item->qty)) === 0);

        if ($allZero) {
            throw new TransitionNotAllowed(__('orders.errors.reduce_cancel_instead'));
        }

        $log = [];

        foreach ($changes as $change) {
            /** @var OrderItem $item */
            $item = $change['item'];
            $newQty = Quantity::fromMilli($change['new']);
            $amounts = $change['new'] === $change['accepted'] && $change['pending'] === 0 && $change['accepted'] > 0
                ? $this->shippedAmounts($item)
                : DocumentTotals::line($newQty, $item->unit_price, $item->discount_pct, $item->vat_rate);

            $item->update(['qty' => $newQty, ...$amounts]);

            if ($item->isGoods()) {
                $this->reservations->release($item, Quantity::fromMilli($change['old'] - $change['new']), $actor);
            }

            $log[] = ['line_no' => (int) $item->line_no, 'old' => Quantity::fromMilli($change['old']), 'new' => $newQty];
        }

        $locked->fill([
            ...DocumentTotals::header($items),
            'sync_state' => $locked->sync_state === SyncState::Failed ? SyncState::Failed : SyncState::Pending,
        ])->save();
        $locked->touch();

        $this->history->event($locked, OrderStatus::Accepted, DocumentHistoryEvent::LinesChanged, $actor, mb_substr($reason, 0, 1000), null, ['lines' => $log]);
        $this->fulfilment->deliverIfFulfilled($locked);

        return $locked;
    }

    /**
     * The sum of a line's completed shipments.
     *
     * @return array{line_total: float, vat_amount: float}
     */
    private function shippedAmounts(OrderItem $item): array
    {
        $rows = $item->deliveryItems()->whereHas('delivery', fn ($query) => $query->completed())->get(['line_total', 'vat_amount']);

        return [
            'line_total' => DocumentTotals::wholeSum($rows->sum(fn ($row): float => (float) $row->line_total)),
            'vat_amount' => DocumentTotals::wholeSum($rows->sum(fn ($row): float => (float) $row->vat_amount)),
        ];
    }

    public static function defaultDeliveryAddressId(Company $company): ?int
    {
        return $company->addresses()->where('type', AddressType::Delivery)->orderByDesc('is_default')->value('id');
    }

    /**
     * "Stock changed while you were confirming: line 2 is now short by 5."
     *
     * @param  array<string, mixed>  $preview
     */
    public static function stockChangedMessage(array $preview): string
    {
        $short = collect($preview['lines'])->where('short', '>', 0)
            ->map(fn (array $line): string => __('orders.accept.short_by', ['line' => $line['line_no'], 'qty' => OfferDocument::quantity($line['short'])]))
            ->implode('; ');

        return __('orders.accept.stock_changed', ['lines' => $short !== '' ? $short : __('orders.accept.nothing_short')]);
    }

    /**
     * @param  OrderStatus|list<OrderStatus>  $expected
     */
    private function lock(Order $order, OrderStatus|array $expected): Order
    {
        $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('orders.errors.gone'));
        }

        if (! in_array($locked->status, is_array($expected) ? $expected : [$expected], true)) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
        }

        return $locked;
    }

    /**
     * Move every active reservation of the order's lines to $status; returns how many.
     */
    private function closeReservations(Order $order, ReservationStatus $status): int
    {
        $itemIds = $order->items()->pluck('id')->map(fn (int $id): string => (string) $id)->all();

        if ($itemIds === []) {
            return 0;
        }

        return StockReservation::query()
            ->where('reservable_type', (new OrderItem)->getMorphClass())
            ->whereIn('reservable_id', $itemIds)
            ->where('status', ReservationStatus::Active)
            ->update(['status' => $status, 'updated_at' => now()]);
    }

    private static function isGoods(OrderItem $item): bool
    {
        return $item->product_id !== null && $item->product !== null && $item->product->kind !== ProductKind::Service;
    }

    /**
     * @return array{contract: string, contract_issued: bool}
     */
    private static function contractMeta(string $number, bool $issued): array
    {
        return ['contract' => $number, 'contract_issued' => $issued];
    }

    private function activeClient(int $companyId): Company
    {
        $company = Company::query()->activeClient()->find($companyId);

        if ($company === null) {
            throw new TransitionNotAllowed(__('crm.offers.errors.client_inactive'));
        }

        return $company;
    }

    private function contactFor(Company $company, ?int $contactUserId): ?int
    {
        if ($contactUserId === null) {
            return null;
        }

        return $company->contacts()->whereKey($contactUserId)->exists() ? $contactUserId : null;
    }

    /**
     * One of the client's addresses, or null (= pickup from our warehouse).
     */
    private function addressFor(Company $company, ?int $addressId): ?int
    {
        if ($addressId === null) {
            return null;
        }

        return $company->addresses()->whereKey($addressId)->exists() ? $addressId : throw new TransitionNotAllowed(__('orders.errors.address_not_client'));
    }

    private static function paymentTerms(mixed $days): ?int
    {
        if ($days === null || $days === '') {
            return null;
        }

        $days = (int) $days;

        return $days >= 0 && $days <= 365 ? $days : throw new TransitionNotAllowed(__('orders.errors.payment_terms'));
    }

    private function priceTypeFor(Company $company, ?int $priceTypeId): int
    {
        $priceTypeId ??= $company->price_type_id;

        if ($priceTypeId === null || ! PriceType::query()->whereKey($priceTypeId)->exists()) {
            throw new TransitionNotAllowed(__('orders.errors.price_type_required'));
        }

        return $priceTypeId;
    }

    private function languageFor(?string $language, ?int $contactUserId): string
    {
        $locales = config('crm.locales');

        if (in_array($language, $locales, true)) {
            return $language;
        }

        $contactLocale = $contactUserId === null ? null : User::query()->whereKey($contactUserId)->value('locale');

        return in_array($contactLocale, $locales, true) ? $contactLocale : 'uz';
    }

    /**
     * SalesLineBuilder::build() plus the offer-price rule (user 2026-11-27): a line copied from the accepted offer
     * (offer_unit_price set) that keeps its product keeps the offer's unit price on every save, also through the
     * "agreement started/ended" re-price; a quantity change on it keeps the price too. A manual price typed on it
     * stays manual; sending it without a manual price again ("Taklif narxini tiklash") restores the offer price and
     * the offer line's price source. A copied line whose product is changed, and every line added to the order, is
     * priced normally. The mark (offer_item_id, offer_unit_price) is carried to the rebuilt rows.
     *
     * @param  list<array<string, mixed>>  $inputs
     * @param  Collection<int, OrderItem>  $existing
     * @return list<array<string, mixed>>
     */
    private function buildLines(Company $company, array $inputs, Collection $existing, ?int $priceTypeId): array
    {
        $inputs = array_values($inputs);
        $copied = [];

        foreach ($inputs as $index => $input) {
            $item = isset($input['item_id']) ? $existing->get($input['item_id']) : null;

            if ($item === null || ! $item->isCopiedFromOffer()) {
                continue;
            }

            if (isset($input['product_id']) && (int) $input['product_id'] !== (int) $item->product_id) {
                continue;
            }

            $isManual = isset($input['unit_price']) && $input['unit_price'] !== '';
            $copied[$index] = ['item' => $item, 'manual' => $isManual];

            if (! $isManual) {
                $inputs[$index]['unit_price'] = (string) $item->offer_unit_price;
            }
        }

        $built = $this->lines->build($company, $inputs, $existing, $priceTypeId);

        foreach ($copied as $index => ['item' => $item, 'manual' => $isManual]) {
            if (! $isManual) {
                $built[$index]['price_source'] = self::offerPriceSource($item);
                // S15a-2: the offer price keeps the offer's list snapshot too (also when restored after a manual edit).
                $built[$index]['list_unit_price'] = self::offerListPrice($item);
            }

            $built[$index]['offer_item_id'] = $item->offer_item_id;
            $built[$index]['offer_unit_price'] = $item->offer_unit_price;
        }

        return $built;
    }

    /**
     * The offer line's list-price snapshot (S15a-2), else the copied line's own.
     */
    private static function offerListPrice(OrderItem $item): ?float
    {
        $offerList = $item->offer_item_id === null ? null : OfferItem::query()->whereKey($item->offer_item_id)->value('list_unit_price');
        $list = $offerList ?? $item->list_unit_price;

        return $list !== null ? (float) $list : null;
    }

    /**
     * Where the offer's price came from: the offer line's source, else the copied line's own (never "manual" unless
     * the offer line itself was manual).
     */
    private static function offerPriceSource(OrderItem $item): PriceSource
    {
        $offerSource = $item->offer_item_id === null ? null : OfferItem::query()->whereKey($item->offer_item_id)->value('price_source');

        if ($offerSource !== null) {
            return $offerSource instanceof PriceSource ? $offerSource : PriceSource::from((string) $offerSource);
        }

        return $item->price_source === PriceSource::Manual ? PriceSource::Base : $item->price_source;
    }

    /**
     * @param  list<OrderItem>  $items
     * @param  list<array<string, mixed>>  $lines
     */
    private static function sameLines(array $items, array $lines): bool
    {
        if (count($items) !== count($lines)) {
            return false;
        }

        foreach ($lines as $index => $line) {
            $item = $items[$index];
            $source = $line['price_source'] instanceof PriceSource ? $line['price_source'] : PriceSource::from((string) $line['price_source']);

            if ((int) $item->line_no !== (int) $line['line_no']
                || $item->product_id !== $line['product_id']
                || $item->sku !== $line['sku'] || $item->name !== $line['name'] || $item->unit !== $line['unit']
                || round((float) $item->vat_rate, 2) !== round((float) $line['vat_rate'], 2)
                || round((float) $item->qty, 3) !== round((float) $line['qty'], 3)
                || round((float) $item->unit_price, 2) !== round((float) $line['unit_price'], 2)
                || round((float) $item->discount_pct, 2) !== round((float) $line['discount_pct'], 2)
                || $item->price_source !== $source) {
                return false;
            }
        }

        return true;
    }
}
