<?php

namespace App\Services\Documents;

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryShortReason;
use App\Enums\DeliveryStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OrderStatus;
use App\Jobs\NotifyCourierOfDelivery;
use App\Models\Company;
use App\Models\CompanyAddress;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DeliveryItemSerial;
use App\Models\DocumentSequence;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\OneC\DeliverySync;
use App\Services\Pricing\StockAvailability;
use App\Services\ServiceTickets\EquipmentRegister;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The only writer of deliveries.status (S10, review 2026-11-11 F1–F33): pending → delivered | partial | cancelled.
 * A delivery ships goods lines of an accepted order: 0 < qty ≤ open (ordered − accepted − on pending deliveries),
 * whole numbers for piece-like units; beyond stock is allowed with a warning. Completion records what the client
 * accepted per line (any short line = partial, with one reason), consumes only the accepted qty of the line's
 * reservation, stores the shipment amounts (F12), queues the 1C shipment and may finish the order (F2).
 * Every method authorises through DeliveryPolicy, runs in one transaction, locks order → order lines → delivery,
 * re-checks the status inside the lock and writes its history rows through StatusRecorder.
 */
class DeliveryWorkflow
{
    public function __construct(
        private StatusRecorder $history,
        private OrderReservations $reservations,
        private OrderFulfilment $fulfilment,
        private StockAvailability $stock,
        private DeliveryPhotos $photos,
        private DeliverySync $oneC,
        private EquipmentRegister $equipment,
    ) {}

    /**
     * A new pending delivery of an accepted order (deliveries.manage).
     *
     * @param  array{method?: ?string, lines: list<array{order_item_id: int, qty: float|int|string}>, address_id?: ?int, address_text?: ?string, address_region?: ?string, contact_name?: ?string, contact_phone?: ?string, assigned_user_id?: ?int, planned_at?: CarbonInterface|string|null, carrier_name?: ?string, tracking_no?: ?string, courier_instructions?: ?string, notes?: ?string}  $input
     * @return array{delivery: Delivery, warnings: list<string>}
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function create(Order $order, User $actor, array $input): array
    {
        Gate::forUser($actor)->authorize('create', [Delivery::class, $order]);

        $method = self::method($input['method'] ?? null);

        $result = DB::transaction(function () use ($order, $actor, $input, $method): array {
            $locked = $this->lockOrder($order);
            $company = Company::withTrashed()->find($locked->company_id);

            if ($company === null || ! $company->isActiveClient()) {
                throw new TransitionNotAllowed(__('deliveries.errors.client_inactive'));
            }

            $this->lockItems($locked);
            $lines = $this->validatedLines($locked, $input['lines'] ?? [], null);
            $courierId = $this->courierFor($method, $input['assigned_user_id'] ?? null);

            $delivery = Delivery::create([
                'number' => DocumentSequence::next('delivery'),
                'status' => DeliveryStatus::Pending,
                'company_id' => $locked->company_id,
                'manager_id' => $locked->manager_id,
                'created_by' => $actor->id,
                'order_id' => $locked->id,
                'warehouse_id' => $this->warehouseFor($locked),
                'assigned_user_id' => $courierId,
                'method' => $method,
                ...$this->addressSnapshot($locked, $company, $method, $input, null),
                'planned_at' => self::plannedAt($input['planned_at'] ?? null),
                'carrier_name' => $method === DeliveryMethod::TransportCompany ? self::text($input['carrier_name'] ?? null, 255) : null,
                'tracking_no' => self::text($input['tracking_no'] ?? null, 64),
                'courier_instructions' => self::text($input['courier_instructions'] ?? null, 2000),
                'notes' => self::text($input['notes'] ?? null, 2000),
            ]);

            $this->writeLines($delivery, $lines);
            $warnings = $this->stockWarnings($delivery, $lines);

            $this->history->record($delivery, null, DeliveryStatus::Pending, $actor, null, null, array_filter([
                'order' => $locked->number,
                'method' => $method->value,
                'courier_id' => $courierId,
                'lines' => count($lines),
                'over_stock' => array_keys($warnings) ?: null,
            ], fn (mixed $value): bool => $value !== null));

            return ['delivery' => $delivery, 'warnings' => array_values($warnings), 'notify' => $courierId];
        });

        $this->notifyCourier($result['delivery'], $result['notify']);

        return ['delivery' => $result['delivery']->load('items'), 'warnings' => $result['warnings']];
    }

    /**
     * Change a pending delivery (deliveries.manage): only the keys given change. Each changed field gets a
     * field_changed history row, a courier change an assigned row, new lines a lines_changed row.
     *
     * @param  array{method?: ?string, lines?: list<array{order_item_id: int, qty: float|int|string}>, address_id?: ?int, address_text?: ?string, address_region?: ?string, contact_name?: ?string, contact_phone?: ?string, assigned_user_id?: ?int, planned_at?: CarbonInterface|string|null, carrier_name?: ?string, tracking_no?: ?string, courier_instructions?: ?string, notes?: ?string}  $input
     * @return array{delivery: Delivery, warnings: list<string>}
     */
    public function update(Delivery $delivery, User $actor, array $input): array
    {
        Gate::forUser($actor)->authorize('update', $delivery);

        $result = DB::transaction(function () use ($delivery, $actor, $input): array {
            $locked = $this->lockOrder($delivery->order_id);
            $this->lockItems($locked);
            $row = $this->lockDelivery($delivery);
            $company = Company::withTrashed()->findOrFail($locked->company_id);

            $method = array_key_exists('method', $input) ? self::method($input['method']) : $row->method;
            $courierId = array_key_exists('assigned_user_id', $input) || $method === DeliveryMethod::Pickup
                ? $this->courierFor($method, array_key_exists('assigned_user_id', $input) ? $input['assigned_user_id'] : $row->assigned_user_id)
                : $row->assigned_user_id;

            $addressKeys = ['address_id', 'address_text', 'address_region', 'contact_name', 'contact_phone'];
            $address = array_intersect_key($input, array_flip($addressKeys)) !== [] || $method !== $row->method
                ? $this->addressSnapshot($locked, $company, $method, $input, $row)
                : [];

            $fields = [
                'method' => $method,
                ...$address,
                ...(array_key_exists('planned_at', $input) ? ['planned_at' => self::plannedAt($input['planned_at'])] : []),
                'carrier_name' => $method === DeliveryMethod::TransportCompany ? (array_key_exists('carrier_name', $input) ? self::text($input['carrier_name'], 255) : $row->carrier_name) : null,
                ...(array_key_exists('tracking_no', $input) ? ['tracking_no' => self::text($input['tracking_no'], 64)] : []),
                ...(array_key_exists('courier_instructions', $input) ? ['courier_instructions' => self::text($input['courier_instructions'], 2000)] : []),
                ...(array_key_exists('notes', $input) ? ['notes' => self::text($input['notes'], 2000)] : []),
            ];

            foreach ($fields as $field => $value) {
                $old = self::plain($row->getAttribute($field));
                $row->setAttribute($field, $value);
                $new = self::plain($row->getAttribute($field));

                if ($old !== $new) {
                    $this->history->event($row, DeliveryStatus::Pending, DocumentHistoryEvent::FieldChanged, $actor, null, null,
                        ['field' => $field, 'old' => $field === 'notes' ? null : $old, 'new' => $field === 'notes' ? null : $new]);
                }
            }

            $warnings = [];

            if (array_key_exists('lines', $input)) {
                $lines = $this->validatedLines($locked, $input['lines'] ?? [], $row);
                $before = $this->lineSnapshot($row);
                $after = collect($lines)->map(fn (array $line): array => ['line_no' => (int) $line['item']->line_no, 'qty' => Quantity::fromMilli($line['milli'])])->values()->all();

                if ($before !== $after) {
                    $row->items()->delete();
                    $this->writeLines($row, $lines);
                    $this->history->event($row, DeliveryStatus::Pending, DocumentHistoryEvent::LinesChanged, $actor, null, null, ['old' => $before, 'new' => $after]);
                }

                $warnings = $this->stockWarnings($row, $lines);
            }

            $notify = null;

            if ($courierId !== $row->assigned_user_id) {
                $this->history->event($row, DeliveryStatus::Pending, DocumentHistoryEvent::Assigned, $actor, null, null, ['old' => $row->assigned_user_id, 'new' => $courierId]);
                $row->assigned_user_id = $courierId;
                $notify = $courierId;
            }

            $row->save();

            return ['delivery' => $row, 'warnings' => array_values($warnings), 'notify' => $notify];
        });

        $this->notifyCourier($result['delivery'], $result['notify']);

        return ['delivery' => $result['delivery']->load('items'), 'warnings' => $result['warnings']];
    }

    /**
     * Give a pending courier/carrier delivery to a courier, or take it away (null). The old courier loses access at
     * once (F20); the new one gets a Telegram notice when linked.
     */
    public function assign(Delivery $delivery, User $actor, ?int $courierId): Delivery
    {
        Gate::forUser($actor)->authorize('assign', $delivery);

        $result = DB::transaction(function () use ($delivery, $actor, $courierId): array {
            $locked = $this->lockOrder($delivery->order_id);
            $this->lockItems($locked);
            $row = $this->lockDelivery($delivery);
            $courierId = $this->courierFor($row->method, $courierId);

            if ($courierId === $row->assigned_user_id) {
                return ['delivery' => $row, 'notify' => null];
            }

            $this->history->event($row, DeliveryStatus::Pending, DocumentHistoryEvent::Assigned, $actor, null, null, ['old' => $row->assigned_user_id, 'new' => $courierId]);
            $row->update(['assigned_user_id' => $courierId]);

            return ['delivery' => $row, 'notify' => $courierId];
        });

        $this->notifyCourier($result['delivery'], $result['notify']);

        return $result['delivery'];
    }

    /**
     * pending → cancelled (deliveries.manage, reason required). Its qty goes back to open; reservations stay.
     */
    public function cancel(Delivery $delivery, User $actor, string $reason): Delivery
    {
        Gate::forUser($actor)->authorize('cancel', $delivery);
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('deliveries.errors.reason_required'));
        }

        return DB::transaction(function () use ($delivery, $actor, $reason): Delivery {
            $locked = $this->lockOrder($delivery->order_id, null);
            $this->lockItems($locked);
            $row = $this->lockDelivery($delivery);

            $row->update(['status' => DeliveryStatus::Cancelled, 'cancelled_at' => now(), 'sync_state' => null]);
            $this->history->record($row, DeliveryStatus::Pending, DeliveryStatus::Cancelled, $actor, mb_substr($reason, 0, 1000));

            return $row;
        });
    }

    /**
     * Signed-note photos added to a completed delivery afterwards (deliveries.manage, decision 4 of 2026-11-11):
     * still at most crm.delivery_photos.max in total; logged as photos_added. Returns the new attachment ids.
     *
     * @param  list<UploadedFile>  $files
     * @return list<int>
     */
    public function addPhotos(Delivery $delivery, User $actor, array $files): array
    {
        Gate::forUser($actor)->authorize('addPhotos', $delivery);

        $files = array_values(array_filter($files));

        if ($files === []) {
            throw new TransitionNotAllowed(__('deliveries.errors.photo_invalid'));
        }

        $this->photos->validate($delivery, $files);
        $stored = $this->photos->store($delivery, $files);

        try {
            return DB::transaction(function () use ($delivery, $actor, $stored): array {
                $row = Delivery::query()->whereKey($delivery->getKey())->lockForUpdate()->firstOrFail();
                $this->photos->validate($row, array_fill(0, count($stored), null), countOnly: true);
                $ids = $this->photos->attach($row, $actor, $stored);
                $this->history->event($row, $row->status, DocumentHistoryEvent::PhotosAdded, $actor, null, null, ['photos' => $ids]);

                return $ids;
            });
        } catch (Throwable $exception) {
            $this->photos->discard($stored);

            throw $exception;
        }
    }

    /**
     * pending → delivered | partial: the assigned courier (deliveries.update-status) or deliveries.manage.
     *
     * @param  array{accepted?: array<int, float|int|string>, recipient_name?: ?string, reason_code?: ?string, reason_text?: ?string, carrier_name?: ?string, tracking_no?: ?string, power_of_attorney_no?: ?string, serials?: array<int, list<string>>, photos?: list<UploadedFile>}  $input  accepted / serials keyed by delivery_items.id; a line not given is accepted in full
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function complete(Delivery $delivery, User $actor, array $input): Delivery
    {
        $this->authorizeComplete($actor, $delivery);

        $photos = array_values(array_filter((array) ($input['photos'] ?? [])));
        $this->photos->validate($delivery, $photos);
        $stored = $this->photos->store($delivery, $photos);

        try {
            return DB::transaction(function () use ($delivery, $actor, $input, $stored): Delivery {
                $locked = $this->lockOrder($delivery->order_id, null);
                $items = $this->lockItems($locked);
                $row = $this->lockDelivery($delivery, completing: true);
                $row->load('items');

                if ($locked->status !== OrderStatus::Accepted) {
                    throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
                }

                $recipient = self::text($input['recipient_name'] ?? null, 255);

                if ($recipient === null) {
                    throw new TransitionNotAllowed(__('deliveries.errors.recipient_required'));
                }

                $tracking = array_key_exists('tracking_no', $input) ? self::text($input['tracking_no'], 64) : $row->tracking_no;

                if ($row->method === DeliveryMethod::TransportCompany && $tracking === null) {
                    throw new TransitionNotAllowed(__('deliveries.errors.tracking_required'));
                }

                $accepted = $this->acceptedQuantities($row, $items, (array) ($input['accepted'] ?? []));
                $short = collect($row->items)->contains(fn (DeliveryItem $item): bool => $accepted[$item->id] < Quantity::milli($item->qty));
                [$reasonCode, $reasonText] = $short ? self::shortReason($input) : [null, null];
                $serials = $this->validatedSerials($row, $items, $accepted, (array) ($input['serials'] ?? []));
                $completedAt = now();

                foreach ($row->items as $item) {
                    $orderItem = $items->firstWhere('id', $item->order_item_id);
                    $milli = $accepted[$item->id];
                    $amounts = $this->shipmentAmounts($orderItem, $row, $milli);
                    $reservation = $milli > 0 ? $this->reservations->consume($orderItem, Quantity::fromMilli($milli), $actor) : null;

                    $item->update([
                        'qty_accepted' => Quantity::fromMilli($milli),
                        'line_total' => $amounts['line_total'],
                        'vat_amount' => $amounts['vat_amount'],
                        'reservation_id' => $reservation?->id,
                    ]);

                    foreach ($serials[$item->id] ?? [] as $serial) {
                        $this->storeSerial($item, $orderItem, $serial);
                    }
                }

                $status = $short ? DeliveryStatus::Partial : DeliveryStatus::Delivered;

                $row->fill([
                    'status' => $status,
                    'delivered_at' => $completedAt,
                    'completed_by' => $actor->id,
                    'recipient_name' => $recipient,
                    'power_of_attorney_no' => $row->method === DeliveryMethod::Pickup ? self::text($input['power_of_attorney_no'] ?? null, 64) : null,
                    'partial_reason_code' => $reasonCode,
                    'partial_reason_text' => $reasonText,
                    'tracking_no' => $tracking,
                    'carrier_name' => $row->method === DeliveryMethod::TransportCompany && array_key_exists('carrier_name', $input) ? (self::text($input['carrier_name'], 255) ?? $row->carrier_name) : $row->carrier_name,
                ])->save();

                // S14 Q1: each serial marks its register unit sold to the client (warranty from today), or flags a
                // conflict; never blocking.
                foreach ($row->items as $item) {
                    $product = $items->firstWhere('id', $item->order_item_id)?->product;

                    foreach ($product === null ? [] : ($serials[$item->id] ?? []) as $serial) {
                        $this->equipment->recordSale($row, $item, $product, $serial, $actor);
                    }
                }

                $attachmentIds = $this->photos->attach($row, $actor, $stored);
                $this->oneC->markCompleted($row);

                $this->history->record($row, DeliveryStatus::Pending, $status, $actor,
                    $short ? mb_substr(trim($reasonCode->label().($reasonText !== null ? ': '.$reasonText : '')), 0, 1000) : null,
                    null, array_filter([
                        'recipient' => $recipient,
                        'reason_code' => $reasonCode?->value,
                        'accepted' => $row->items->map(fn (DeliveryItem $item): array => ['line_no' => (int) $item->line_no, 'qty' => (float) $item->qty, 'accepted' => (float) $item->qty_accepted])->values()->all(),
                        'photos' => $attachmentIds ?: null,
                        'serials' => array_sum(array_map('count', $serials)) ?: null,
                        'completed_by_creator' => $row->created_by === $actor->id ?: null,
                        'by_courier' => $row->assigned_user_id === $actor->id ?: null,
                    ], fn (mixed $value): bool => $value !== null));

                $this->fulfilment->deliverIfFulfilled($locked, $row->number);

                return $row;
            });
        } catch (Throwable $exception) {
            $this->photos->discard($stored);

            throw $exception;
        }
    }

    /**
     * Couriers (and every other non-manager) out of scope get 404, lacking the right 403; the status is checked
     * under the lock so a second completer is told who finished it first (F22).
     */
    private function authorizeComplete(User $actor, Delivery $delivery): void
    {
        $response = Gate::forUser($actor)->inspect('complete', $delivery);

        if ($response->allowed()) {
            return;
        }

        $mayComplete = $delivery->isVisibleTo($actor)
            && ($actor->can('deliveries.manage') || ($actor->can('deliveries.update-status') && $delivery->assigned_user_id === $actor->id));

        if (! $mayComplete || ! $delivery->isCompleted()) {
            $response->authorize();
        }
    }

    private function lockOrder(Order|string $order, ?OrderStatus $expected = OrderStatus::Accepted): Order
    {
        $locked = Order::query()->whereKey($order instanceof Order ? $order->getKey() : $order)->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('orders.errors.gone'));
        }

        if ($expected !== null && $locked->status !== $expected) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
        }

        return $locked;
    }

    /**
     * @return Collection<int, OrderItem>
     */
    private function lockItems(Order $order): Collection
    {
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->sortBy('line_no')->values();
        $items->load('product');
        $order->setRelation('items', $items);

        return $items;
    }

    private function lockDelivery(Delivery $delivery, bool $completing = false): Delivery
    {
        $row = Delivery::query()->whereKey($delivery->getKey())->lockForUpdate()->first();

        if ($row === null) {
            throw new TransitionNotAllowed(__('deliveries.errors.gone'));
        }

        if ($completing && $row->isCompleted()) {
            $by = User::query()->whereKey($row->completed_by)->value('name') ?? '—';

            throw new TransitionNotAllowed(__('deliveries.errors.already_completed', [
                'name' => $by,
                'time' => $row->delivered_at?->copy()->setTimezone(config('app.timezone'))->format('H:i') ?? '—',
            ]));
        }

        if ($row->status !== DeliveryStatus::Pending) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $row->status->label()]));
        }

        return $row;
    }

    /**
     * The requested lines, each a goods line of this order with 0 < qty ≤ open (this delivery's own current qty
     * counts as open again when it is being edited), whole for piece-like units.
     *
     * @param  list<array{order_item_id?: mixed, qty?: mixed}>  $input
     * @return list<array{item: OrderItem, milli: int}>
     */
    private function validatedLines(Order $order, array $input, ?Delivery $own): array
    {
        if ($input === []) {
            throw new TransitionNotAllowed(__('deliveries.errors.no_lines'));
        }

        $quantities = $order->lineQuantities();
        $ownMilli = $own === null ? [] : $own->items()->get()->mapWithKeys(fn (DeliveryItem $item): array => [$item->order_item_id => Quantity::milli($item->qty)])->all();
        $lines = [];

        foreach ($input as $line) {
            $item = $order->items->firstWhere('id', (int) ($line['order_item_id'] ?? 0));

            if ($item === null) {
                throw new TransitionNotAllowed(__('deliveries.errors.line_not_in_order'));
            }

            if (! $item->isGoods()) {
                throw new TransitionNotAllowed(__('deliveries.errors.line_not_goods', ['line' => $item->line_no]));
            }

            if (isset($lines[$item->id])) {
                throw new TransitionNotAllowed(__('deliveries.errors.line_twice', ['line' => $item->line_no]));
            }

            $qty = $line['qty'] ?? null;

            if (! is_numeric($qty) || (float) $qty <= 0) {
                throw new TransitionNotAllowed(__('deliveries.errors.bad_qty', ['line' => $item->line_no]));
            }

            if (! Quantity::fitsUnit($qty, $item->unit)) {
                throw new TransitionNotAllowed(__(Quantity::isWholeUnit($item->unit) ? 'deliveries.errors.whole_qty' : 'deliveries.errors.bad_qty', ['line' => $item->line_no, 'unit' => $item->unit]));
            }

            $open = Quantity::milli($quantities[$item->id]['open']) + ($ownMilli[$item->id] ?? 0);
            $milli = Quantity::milli($qty);

            if ($milli > $open) {
                throw new TransitionNotAllowed(__('deliveries.errors.over_open', [
                    'line' => $item->line_no,
                    'open' => OfferDocument::quantity(Quantity::fromMilli(max(0, $open))),
                    'unit' => $item->unit,
                ]));
            }

            $lines[$item->id] = ['item' => $item, 'milli' => $milli];
        }

        return array_values(collect($lines)->sortBy(fn (array $line): int => (int) $line['item']->line_no)->all());
    }

    /**
     * @param  list<array{item: OrderItem, milli: int}>  $lines
     */
    private function writeLines(Delivery $delivery, array $lines): void
    {
        foreach ($lines as $index => $line) {
            $delivery->items()->create([
                'line_no' => $index + 1,
                'order_item_id' => $line['item']->id,
                'qty' => Quantity::fromMilli($line['milli']),
            ]);
        }
    }

    /**
     * @return list<array{line_no: int, qty: float}>
     */
    private function lineSnapshot(Delivery $delivery): array
    {
        return $delivery->items()->with('orderItem')->get()
            ->map(fn (DeliveryItem $item): array => ['line_no' => (int) $item->orderItem->line_no, 'qty' => (float) $item->qty])
            ->sortBy('line_no')->values()->all();
    }

    /**
     * Lines shipped beyond 1C's on-hand stock in the delivery's warehouse (all pending deliveries of the product
     * counted) or flagged short at acceptance: allowed (decision 4), but 1C may refuse to post the shipment.
     *
     * @param  list<array{item: OrderItem, milli: int}>  $lines
     * @return array<int, string> keyed by order line no
     */
    private function stockWarnings(Delivery $delivery, array $lines): array
    {
        $productIds = collect($lines)->map(fn (array $line): int => (int) $line['item']->product_id)->unique()->values()->all();
        $onHand = StockBalance::query()->whereIn('product_id', $productIds)
            ->when($delivery->warehouse_id !== null, fn ($query) => $query->where('warehouse_id', $delivery->warehouse_id))
            ->groupBy('product_id')->selectRaw('product_id, SUM(on_hand) as qty')->pluck('qty', 'product_id');
        $pending = DeliveryItem::query()
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->join('order_items', 'order_items.id', '=', 'delivery_items.order_item_id')
            ->where('deliveries.status', DeliveryStatus::Pending->value)->whereNull('deliveries.deleted_at')
            ->whereIn('order_items.product_id', $productIds)
            ->groupBy('order_items.product_id')->selectRaw('order_items.product_id as product_id, SUM(delivery_items.qty) as qty')
            ->pluck('qty', 'product_id');

        $warnings = [];

        foreach ($lines as $line) {
            $item = $line['item'];
            $available = Quantity::milli($onHand[$item->product_id] ?? 0);

            if ($item->is_backorder || Quantity::milli($pending[$item->product_id] ?? 0) > $available) {
                $warnings[(int) $item->line_no] = __('deliveries.warnings.over_stock', [
                    'line' => $item->line_no,
                    'name' => $item->name,
                    'available' => OfferDocument::quantity(Quantity::fromMilli(max(0, $available))),
                    'qty' => OfferDocument::quantity(Quantity::fromMilli($line['milli'])),
                    'unit' => $item->unit,
                ]);
            }
        }

        return $warnings;
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @param  array<int|string, mixed>  $input
     * @return array<int, int> accepted thousandths per delivery_items.id
     */
    private function acceptedQuantities(Delivery $delivery, Collection $items, array $input): array
    {
        $accepted = [];

        foreach ($delivery->items as $item) {
            $orderItem = $items->firstWhere('id', $item->order_item_id);
            $value = array_key_exists($item->id, $input) ? $input[$item->id] : $item->qty;

            if (! is_numeric($value) || (float) $value < 0 || Quantity::milli($value) > Quantity::milli($item->qty)) {
                throw new TransitionNotAllowed(__('deliveries.errors.bad_accepted', ['line' => $orderItem?->line_no ?? $item->line_no, 'qty' => OfferDocument::quantity((float) $item->qty)]));
            }

            if (! Quantity::fitsUnit($value, $orderItem?->unit)) {
                throw new TransitionNotAllowed(__('deliveries.errors.whole_qty', ['line' => $orderItem?->line_no ?? $item->line_no, 'unit' => $orderItem?->unit]));
            }

            $accepted[$item->id] = Quantity::milli($value);
        }

        return $accepted;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: DeliveryShortReason, 1: ?string}
     */
    private static function shortReason(array $input): array
    {
        $code = DeliveryShortReason::tryFrom((string) ($input['reason_code'] ?? ''));

        if ($code === null) {
            throw new TransitionNotAllowed(__('deliveries.errors.reason_code_required'));
        }

        $text = self::text($input['reason_text'] ?? null, 1000);

        if ($code->needsText() && $text === null) {
            throw new TransitionNotAllowed(__('deliveries.errors.reason_text_required'));
        }

        return [$code, $text];
    }

    /**
     * Optional serials (G6) on serialized lines, stored on the delivery line and (S14 Q1) linked to the equipment
     * register on completion: at most the accepted qty, each at most 64 characters, unique per product (trimmed, case-insensitive)
     * within this delivery and across every earlier delivery; the delivery_item_serials unique index backs it up.
     *
     * @param  Collection<int, OrderItem>  $items
     * @param  array<int, int>  $accepted
     * @param  array<int|string, mixed>  $input
     * @return array<int, list<string>>
     */
    private function validatedSerials(Delivery $delivery, Collection $items, array $accepted, array $input): array
    {
        $result = [];
        $seen = [];

        foreach ($delivery->items as $item) {
            $serials = array_values((array_filter(array_map(fn (mixed $serial): string => trim((string) $serial), (array) ($input[$item->id] ?? [])), fn (string $serial): bool => $serial !== '')));

            if ($serials === []) {
                continue;
            }

            $orderItem = $items->firstWhere('id', $item->order_item_id);

            if (! (bool) $orderItem?->product?->is_serialized) {
                throw new TransitionNotAllowed(__('deliveries.errors.serials_not_serialized', ['line' => $orderItem?->line_no]));
            }

            if (count($serials) * 1000 > $accepted[$item->id]) {
                throw new TransitionNotAllowed(__('deliveries.errors.serials_too_many', ['line' => $orderItem->line_no]));
            }

            foreach ($serials as $serial) {
                $key = $orderItem->product_id.'|'.DeliveryItemSerial::normalize($serial);

                if (mb_strlen($serial) > 64 || isset($seen[$key])) {
                    throw new TransitionNotAllowed(__('deliveries.errors.serial_invalid', ['serial' => $serial]));
                }

                $seen[$key] = true;
                $earlier = self::serialTakenOn((int) $orderItem->product_id, $serial);

                if ($earlier !== null) {
                    throw new TransitionNotAllowed(__('deliveries.errors.serial_taken', ['serial' => $serial, 'number' => $earlier]));
                }
            }

            $result[$item->id] = $serials;
        }

        return $result;
    }

    /**
     * The number of the delivery that already recorded this product's serial in the unit's current cycle (S14 R3: a
     * unit returned to stock starts a new cycle, so its serial may go out again), or null.
     */
    private static function serialTakenOn(int $productId, string $serial): ?string
    {
        return DeliveryItemSerial::query()
            ->where('product_id', $productId)
            ->where('serial_normalized', DeliveryItemSerial::normalize($serial))
            ->where('cycle', EquipmentRegister::cycleFor($productId, $serial))
            ->with('deliveryItem.delivery')
            ->first()?->deliveryItem?->delivery?->number;
    }

    /**
     * Store one serial; a concurrent completion that took it first hits the unique index and is told which delivery.
     */
    private function storeSerial(DeliveryItem $item, OrderItem $orderItem, string $serial): void
    {
        try {
            DB::transaction(fn () => $item->serials()->create([
                'product_id' => $orderItem->product_id,
                'serial' => $serial,
                'serial_normalized' => DeliveryItemSerial::normalize($serial),
                'cycle' => EquipmentRegister::cycleFor((int) $orderItem->product_id, $serial),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new TransitionNotAllowed(__('deliveries.errors.serial_taken', ['serial' => $serial, 'number' => self::serialTakenOn((int) $orderItem->product_id, $serial) ?? '—']));
        }
    }

    /**
     * F12: this shipment's amount for the line, given what earlier completed deliveries of the line accepted.
     *
     * @return array{line_total: float, vat_amount: float}
     */
    private function shipmentAmounts(OrderItem $orderItem, Delivery $delivery, int $milli): array
    {
        $earlier = DeliveryItem::query()
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->where('delivery_items.order_item_id', $orderItem->id)
            ->where('delivery_items.delivery_id', '!=', $delivery->id)
            ->whereIn('deliveries.status', [DeliveryStatus::Delivered->value, DeliveryStatus::Partial->value])
            ->whereNull('deliveries.deleted_at')
            ->get(['delivery_items.qty_accepted', 'delivery_items.line_total', 'delivery_items.vat_amount']);

        return DocumentTotals::part(
            $orderItem->only(['line_total', 'vat_amount', 'qty', 'unit_price', 'discount_pct', 'vat_rate']),
            Quantity::fromMilli($milli),
            $earlier->sum(fn (DeliveryItem $row): float => (float) $row->qty_accepted),
            $earlier->sum(fn (DeliveryItem $row): float => (float) $row->line_total),
            $earlier->sum(fn (DeliveryItem $row): float => (float) $row->vat_amount),
        );
    }

    /**
     * The address snapshot (F18): pickup has none; courier and transport company need one, from one of the client's
     * addresses (default: the order's delivery address) or typed in, with the contact defaulting to the address's
     * contact, else the order's contact person.
     *
     * @param  array<string, mixed>  $input
     * @return array{address_id: ?int, address_text: ?string, address_region: ?string, contact_name: ?string, contact_phone: ?string}
     */
    private function addressSnapshot(Order $order, Company $company, DeliveryMethod $method, array $input, ?Delivery $current): array
    {
        if (! $method->needsAddress()) {
            return ['address_id' => null, 'address_text' => null, 'address_region' => null, 'contact_name' => null, 'contact_phone' => null];
        }

        $addressId = array_key_exists('address_id', $input) ? $input['address_id'] : ($current?->address_id ?? $order->delivery_address_id);
        $address = null;

        if ($addressId !== null && $addressId !== '') {
            $address = CompanyAddress::query()->where('company_id', $company->id)->whereKey((int) $addressId)->first();

            if ($address === null) {
                throw new TransitionNotAllowed(__('orders.errors.address_not_client'));
            }
        }

        // A new delivery, another saved address or a switch from pickup takes the address's values; otherwise the
        // current snapshot stays. A value given in $input always wins (empty = the address's value).
        $fresh = $current === null || $address?->id !== $current->address_id || ! $current->method->needsAddress();
        $pick = fn (string $key, ?string $fromAddress, int $max): ?string => match (true) {
            array_key_exists($key, $input) => self::text($input[$key], $max) ?? $fromAddress,
            $fresh => $fromAddress,
            default => $current->getAttribute($key),
        };

        $text = $pick('address_text', $address === null ? null : trim(implode(', ', array_filter([$address->address, $address->city]))), 2000);

        if ($text === null) {
            throw new TransitionNotAllowed(__('deliveries.errors.address_required'));
        }

        $contact = $order->contact_user_id === null ? null : User::query()->find($order->contact_user_id);

        return [
            'address_id' => $address?->id,
            'address_text' => $text,
            'address_region' => $pick('address_region', $address?->region, 64),
            'contact_name' => $pick('contact_name', $address?->contact_name ?: $contact?->name, 255),
            'contact_phone' => $pick('contact_phone', $address?->contact_phone ?: ($contact?->phone ?: $contact?->work_phone), 32),
        ];
    }

    /**
     * Pickup never has a courier; otherwise a staff member who may complete deliveries, or none yet.
     */
    private function courierFor(DeliveryMethod $method, mixed $courierId): ?int
    {
        if ($method === DeliveryMethod::Pickup || $courierId === null || $courierId === '') {
            return null;
        }

        $courier = User::query()->find((int) $courierId);

        if ($courier === null || ! $courier->can('deliveries.update-status')) {
            throw new TransitionNotAllowed(__('deliveries.errors.not_a_courier'));
        }

        return $courier->id;
    }

    /**
     * Fixed to the warehouse the order is reserved in (F8.4), else the default one.
     */
    private function warehouseFor(Order $order): ?int
    {
        $itemIds = $order->items->map(fn (OrderItem $item): string => (string) $item->id)->all();

        return StockReservation::query()
            ->where('reservable_type', (new OrderItem)->getMorphClass())
            ->whereIn('reservable_id', $itemIds)
            ->orderBy('id')
            ->value('warehouse_id') ?? $this->stock->defaultWarehouseId();
    }

    private function notifyCourier(Delivery $delivery, ?int $courierId): void
    {
        if ($courierId === null) {
            return;
        }

        $courier = User::query()->find($courierId);

        if ($courier !== null && $courier->hasTelegram()) {
            NotifyCourierOfDelivery::dispatch($delivery->id, $courierId);
        }
    }

    private static function method(mixed $value): DeliveryMethod
    {
        if ($value === null || $value === '') {
            return DeliveryMethod::Courier;
        }

        return $value instanceof DeliveryMethod ? $value : (DeliveryMethod::tryFrom((string) $value) ?? throw new TransitionNotAllowed(__('deliveries.errors.bad_method')));
    }

    private static function plannedAt(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return $value instanceof CarbonInterface ? Carbon::instance($value) : Carbon::parse((string) $value, config('app.timezone'));
        } catch (Throwable) {
            throw new TransitionNotAllowed(__('deliveries.errors.bad_date'));
        }
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof CarbonInterface => $value->format('Y-m-d H:i'),
            $value instanceof BackedEnum => $value->value,
            default => $value,
        };
    }
}
