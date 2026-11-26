<?php

namespace App\Services\ServiceTickets;

use App\Enums\DeliveryStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentManualTask;
use App\Enums\EquipmentOrigin;
use App\Enums\EquipmentStatus;
use App\Enums\EquipmentTestDecision;
use App\Enums\ReservationStatus;
use App\Enums\SerialConflictKind;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DeliveryItemSerial;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Search\SearchTerm;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The equipment register (S14 Q1, Q9, R3, R4, R12; review §2, §6.1). The only writer of a unit's owner, warranty and
 * status outside receipts and service tickets:
 *  - a completed delivery's serials mark their units sold to the client (found by product + normalised serial, else
 *    created); a unit owned by someone else, held, on an open ticket, written off or deleted is never overwritten and
 *    never blocks the courier: a serial conflict is flagged instead;
 *  - "Return to stock" (R3) puts a sold unit back in our stock, so its serial may go out on a new delivery;
 *  - a failed pre-sale test waits for Repair / Write off / Return to supplier (R12);
 *  - hand edits (technical service, admin): changing the owner, the warranty end or the product needs a reason
 *    (review §6.1, B); every change is logged old → new. Nothing is ever deleted.
 */
class EquipmentRegister
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * The delivery-serial cycle a new delivery of this serial gets: the unit's stock_returns (0 without a unit). A
     * serial already on a delivery of the same cycle is taken (S10 uniqueness, relaxed by R3).
     */
    public static function cycleFor(int $productId, string $serial): int
    {
        return (int) Equipment::withTrashed()->where('product_id', $productId)
            ->where('serial_normalized', Equipment::normalizeSerial($serial))->value('stock_returns');
    }

    /**
     * A serial handed over on a completed delivery (inside the delivery transaction). Review §2 table.
     */
    public function recordSale(Delivery $delivery, DeliveryItem $item, Product $product, string $serial, ?User $actor): Equipment
    {
        $soldOn = Carbon::parse(($delivery->delivered_at ?? now())->copy()->setTimezone((string) config('app.timezone'))->toDateString());
        $unit = Equipment::withTrashed()->where('product_id', $product->id)
            ->where('serial_normalized', Equipment::normalizeSerial($serial))->lockForUpdate()->first();

        if ($unit === null) {
            try {
                $unit = DB::transaction(fn (): Equipment => Equipment::create([
                    'product_id' => $product->id,
                    'serial_number' => $serial,
                    'company_id' => $delivery->company_id,
                    'delivery_item_id' => $item->id,
                    'condition' => EquipmentCondition::New,
                    'status' => EquipmentStatus::Sold,
                    'origin' => EquipmentOrigin::Delivery,
                    'sold_at' => $soldOn,
                    'warranty_until' => Equipment::warrantyEnd($product, $soldOn),
                ]));
            } catch (UniqueConstraintViolationException) {
                $unit = Equipment::withTrashed()->where('product_id', $product->id)
                    ->where('serial_normalized', Equipment::normalizeSerial($serial))->lockForUpdate()->firstOrFail();

                return $this->flagConflict($unit, $item, SerialConflictKind::OtherOwner, $actor, $delivery);
            }

            $this->history->record($unit, null, EquipmentStatus::Sold, $actor, null, $actor === null ? StatusChangeSource::System : null,
                ['delivery' => $delivery->number, 'company_id' => $delivery->company_id, 'warranty_until' => $unit->warranty_until?->toDateString()],
                DocumentHistoryEvent::UnitSold);

            return $unit;
        }

        $openTicket = $unit->trashed() ? null : $unit->openTicket();

        $kind = match (true) {
            $unit->trashed() => SerialConflictKind::Deleted,
            $unit->status === EquipmentStatus::WrittenOff => SerialConflictKind::WrittenOff,
            $openTicket !== null && $openTicket->type !== ServiceTicketType::PreSale => SerialConflictKind::OpenTicket,
            $unit->status === EquipmentStatus::InStock => null,
            // Held as a serialized part on a ticket line (not for a test): never taken from under the ticket.
            $unit->status === EquipmentStatus::Reserved && $unit->test_failed_at === null && ! self::hasOpenTest($unit) => SerialConflictKind::OpenTicket,
            $unit->status === EquipmentStatus::Reserved => null,
            // A hand-entered unit of this client with no sale on record: this delivery is its sale.
            in_array($unit->status, [EquipmentStatus::Sold, EquipmentStatus::ClientOwned], true)
                && (int) $unit->company_id === (int) $delivery->company_id && $unit->delivery_item_id === null => null,
            default => SerialConflictKind::OtherOwner,
        };

        if ($kind !== null) {
            return $this->flagConflict($unit, $item, $kind, $actor, $delivery);
        }

        $from = $unit->status;
        $underTest = $from === EquipmentStatus::Reserved;

        $unit->fill([
            'company_id' => $delivery->company_id,
            'delivery_item_id' => $item->id,
            'status' => EquipmentStatus::Sold,
            'sold_at' => $soldOn,
            'warranty_until' => Equipment::warrantyEnd($product, $soldOn),
        ])->save();

        $this->history->record($unit, $from, EquipmentStatus::Sold, $actor, null, $actor === null ? StatusChangeSource::System : null, array_filter([
            'delivery' => $delivery->number,
            'company_id' => $delivery->company_id,
            'warranty_until' => $unit->warranty_until?->toDateString(),
            'under_test' => $underTest ?: null,
        ]), DocumentHistoryEvent::UnitSold);

        if ($underTest) {
            // Review §2: don't block the courier; flag it on the unit and note it on the pre-sale ticket. The hold is
            // moot now (the order's reservation was consumed), so it is released.
            $unit->forceFill(['serial_conflict_kind' => SerialConflictKind::UnderTest, 'serial_conflict_delivery_item_id' => $item->id, 'serial_conflict_at' => now()])->save();
            $this->releaseHold($unit, $actor);
            $ticket = $unit->serviceTickets()->where('type', ServiceTicketType::PreSale)->latest()->first();

            if ($ticket !== null) {
                $this->history->event($ticket, $ticket->status, DocumentHistoryEvent::SoldDuringTest, $actor, $delivery->number, $actor === null ? StatusChangeSource::System : null, ['delivery' => $delivery->number]);
            }
        }

        return $unit;
    }

    /**
     * One-time backfill (review §2, §8 default 10): link the serials of deliveries completed since S10 with the same
     * rules. Idempotent: a serial already linked to its delivery line (sold or flagged) is skipped. Returns
     * [linked, conflicts].
     *
     * @return array{linked: int, conflicts: int, skipped: int}
     */
    public function backfill(): array
    {
        $result = ['linked' => 0, 'conflicts' => 0, 'skipped' => 0];

        DeliveryItemSerial::query()->with(['deliveryItem.delivery', 'product'])->orderBy('id')->chunkById(200, function ($serials) use (&$result): void {
            foreach ($serials as $serial) {
                $item = $serial->deliveryItem;
                $delivery = $item?->delivery;

                if ($delivery === null || ! in_array($delivery->status, [DeliveryStatus::Delivered, DeliveryStatus::Partial], true) || $serial->product === null) {
                    $result['skipped']++;

                    continue;
                }

                $linked = Equipment::withTrashed()->where('product_id', $serial->product_id)->where('serial_normalized', $serial->serial_normalized)
                    ->where(fn ($query) => $query->where('delivery_item_id', $item->id)->orWhere('serial_conflict_delivery_item_id', $item->id))->exists();

                if ($linked) {
                    $result['skipped']++;

                    continue;
                }

                DB::transaction(function () use ($delivery, $item, $serial, &$result): void {
                    $unit = $this->recordSale($delivery, $item, $serial->product, $serial->serial, null);
                    $unit->serial_conflict_delivery_item_id === $item->id && $unit->serial_conflict_kind !== SerialConflictKind::UnderTest
                        ? $result['conflicts']++
                        : $result['linked']++;
                });
            }
        });

        return $result;
    }

    /**
     * Intake lookup by serial alone, across every product (review §2, E1): from 3 characters, contains, at most 20,
     * exact matches first.
     *
     * @return Collection<int, Equipment>
     */
    public function searchSerial(string $term): Collection
    {
        $term = Equipment::normalizeSerial($term);

        if (mb_strlen($term) < 3) {
            return new Collection;
        }

        return Equipment::query()
            ->where(fn ($query) => SearchTerm::like($query, 'serial_normalized', $term))
            ->with(['product', 'company'])
            ->orderByRaw('case when serial_normalized = ? then 0 else 1 end', [$term])
            ->orderByDesc('id')
            ->limit(20)
            ->get();
    }

    /**
     * A unit typed by hand at intake or on the register (review §2 "Manual units"): product or a model text, serial,
     * owner, optional sold date and warranty end with its source. Sold when we sold it, else the client's own.
     *
     * @param  array{product_id?: ?int, model_text?: ?string, serial: string, company_id?: ?int, sold_by_us?: bool, sold_at?: ?string, warranty_until?: ?string, warranty_source_note?: ?string, condition?: ?string, counter_reading?: ?int, notes?: ?string}  $input
     *
     * @throws TransitionNotAllowed
     */
    public function createManual(User $actor, array $input, bool $authorize = true): Equipment
    {
        if ($authorize && ! $actor->can('equipment.manage') && ! $actor->can('service-tickets.manage')) {
            throw new AuthorizationException;
        }

        $serial = self::serial($input['serial'] ?? null);
        $productId = filled($input['product_id'] ?? null) ? (int) $input['product_id'] : null;
        $model = self::text($input['model_text'] ?? null, 255);

        if ($productId === null && $model === null) {
            throw new TransitionNotAllowed(__('service.errors.unit_needs_model'));
        }

        if ($productId !== null && ! Product::query()->whereKey($productId)->exists()) {
            throw new TransitionNotAllowed(__('service.errors.product_missing'));
        }

        $companyId = filled($input['company_id'] ?? null) ? (int) $input['company_id'] : null;
        $soldByUs = (bool) ($input['sold_by_us'] ?? false);

        if ($companyId === null) {
            throw new TransitionNotAllowed(__('service.errors.unit_needs_owner'));
        }

        self::validOwner($companyId, $actor);

        try {
            $unit = DB::transaction(fn (): Equipment => Equipment::create([
                'product_id' => $productId,
                'model_text' => $model,
                'serial_number' => $serial,
                'company_id' => $companyId,
                'condition' => EquipmentCondition::tryFrom((string) ($input['condition'] ?? '')) ?? EquipmentCondition::New,
                'status' => $soldByUs && $productId !== null ? EquipmentStatus::Sold : EquipmentStatus::ClientOwned,
                'origin' => EquipmentOrigin::Manual,
                'sold_at' => self::date($input['sold_at'] ?? null),
                'warranty_until' => self::date($input['warranty_until'] ?? null),
                'warranty_source_note' => self::text($input['warranty_source_note'] ?? null, 1000),
                'counter_reading' => filled($input['counter_reading'] ?? null) ? max(0, (int) $input['counter_reading']) : null,
                'notes' => self::text($input['notes'] ?? null, 2000),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new TransitionNotAllowed(__('service.errors.serial_exists', ['serial' => $serial]));
        }

        $this->history->record($unit, null, $unit->status, $actor, null, null, array_filter(['origin' => 'manual', 'warranty_until' => $unit->warranty_until?->toDateString()]));

        return $unit;
    }

    /**
     * Hand edits (equipment.manage: technical service, admin). Owner, warranty end and product changes need a reason
     * (review §6.1, B); every changed field is logged old → new. A serial change is re-normalised and re-checked.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function update(Equipment $unit, User $actor, array $input, ?string $reason = null): Equipment
    {
        $this->authorizeManage($actor);
        $reason = self::text($reason, 1000);

        return DB::transaction(function () use ($unit, $actor, $input, $reason): Equipment {
            $row = Equipment::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            $values = [];

            foreach (['serial_number', 'product_id', 'model_text', 'condition', 'counter_reading', 'notes', 'company_id', 'sold_at', 'warranty_until', 'supplier_warranty_until', 'warranty_source_note'] as $field) {
                if (! array_key_exists($field, $input)) {
                    continue;
                }

                $values[$field] = match ($field) {
                    'serial_number' => self::serial($input[$field]),
                    'product_id', 'company_id' => filled($input[$field]) ? (int) $input[$field] : null,
                    'counter_reading' => filled($input[$field]) ? max(0, (int) $input[$field]) : null,
                    'condition' => EquipmentCondition::tryFrom((string) $input[$field]) ?? throw new TransitionNotAllowed(__('service.errors.condition_invalid')),
                    'sold_at', 'warranty_until', 'supplier_warranty_until' => self::date($input[$field]),
                    'model_text' => self::text($input[$field], 255),
                    default => self::text($input[$field], 2000),
                };
            }

            $changes = [];

            foreach ($values as $field => $value) {
                $old = $row->getAttribute($field);
                $oldText = $old instanceof CarbonInterface ? $old->toDateString() : ($old instanceof \BackedEnum ? $old->value : $old);
                $newText = $value instanceof CarbonInterface ? $value->toDateString() : ($value instanceof \BackedEnum ? $value->value : $value);

                if ((string) $oldText !== (string) $newText) {
                    $changes[$field] = ['from' => $oldText, 'to' => $newText];
                }
            }

            if ($changes === []) {
                return $row;
            }

            if (array_key_exists('company_id', $changes)) {
                self::validOwner($values['company_id'], $actor);
            }

            if (array_key_exists('product_id', $changes) && $values['product_id'] !== null && ! Product::withTrashed()->whereKey($values['product_id'])->exists()) {
                throw TransitionNotAllowed::on('product_id', __('service.errors.product_missing'));
            }

            if (array_intersect(array_keys($changes), ['company_id', 'warranty_until', 'product_id']) !== [] && $reason === null) {
                throw TransitionNotAllowed::on('reason', __('service.errors.reason_required_owner_warranty'));
            }

            if (array_key_exists('product_id', $changes) && $values['product_id'] === null && blank($values['model_text'] ?? $row->model_text)) {
                throw new TransitionNotAllowed(__('service.errors.unit_needs_model'));
            }

            try {
                $row->fill(array_intersect_key($values, $changes))->save();
            } catch (UniqueConstraintViolationException) {
                throw TransitionNotAllowed::on('serial_number', __('service.errors.serial_exists', ['serial' => $values['serial_number'] ?? $row->serial_number]));
            }

            foreach ($changes as $field => $change) {
                $this->history->event($row, $row->status, DocumentHistoryEvent::FieldChanged, $actor, $reason, null, ['field' => $field, ...$change]);
            }

            return $row;
        });
    }

    /**
     * "Omborga qaytarish…" (R3, B): a sold unit (or a client's unit of one of our products) comes back into our stock:
     * owner, sale date and warranty end cleared, the product kept, stock_returns + 1 (its serial may go on a new
     * delivery), a manual "re-grade / return in 1C" reminder. Refused while a ticket is open.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function returnToStock(Equipment $unit, User $actor, string $reason): Equipment
    {
        $this->authorizeManage($actor);
        $reason = self::required($reason);

        return DB::transaction(function () use ($unit, $actor, $reason): Equipment {
            $row = Equipment::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();

            if (! in_array($row->status, [EquipmentStatus::Sold, EquipmentStatus::ClientOwned], true) || $row->product_id === null) {
                throw new TransitionNotAllowed(__('service.errors.return_not_sold'));
            }

            if (($open = $row->openTicket()) !== null) {
                throw new TransitionNotAllowed(__('service.errors.unit_has_open_ticket', ['number' => $open->number]));
            }

            $from = $row->status;
            $previous = ['company_id' => $row->company_id, 'warranty_until' => $row->warranty_until?->toDateString()];

            $row->fill([
                'status' => EquipmentStatus::InStock,
                'company_id' => null,
                'sold_at' => null,
                'warranty_until' => null,
                'stock_returns' => (int) $row->stock_returns + 1,
                'returned_to_stock_at' => now(),
                'manual_1c_reminder' => EquipmentManualTask::ReturnToStock,
                'manual_1c_done_at' => null,
                'manual_1c_done_by' => null,
            ])->save();

            $this->history->record($row, $from, EquipmentStatus::InStock, $actor, $reason, null, $previous, DocumentHistoryEvent::ReturnedToStock);

            return $row;
        });
    }

    /**
     * A failed pre-sale test's decision (R12): Repair opens an internal workshop repair ticket (the unit stays held);
     * Write off and Return to supplier end the hold (reservation released, unit written off) with a manual 1C task.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function decideFailedTest(Equipment $unit, User $actor, EquipmentTestDecision $decision, ?string $text = null): Equipment
    {
        $this->authorizeManage($actor);
        $text = $decision === EquipmentTestDecision::Repair ? self::text($text, 1000) : self::required((string) $text);

        $result = DB::transaction(function () use ($unit, $actor, $decision, $text): Equipment {
            $row = Equipment::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();

            if (! $row->awaitsTestDecision()) {
                throw new TransitionNotAllowed(__('service.errors.no_test_decision_needed'));
            }

            $row->fill(['test_decision' => $decision, 'test_decided_at' => now()]);

            if ($decision === EquipmentTestDecision::Repair) {
                $row->save();
                $this->history->event($row, $row->status, DocumentHistoryEvent::TestDecided, $actor, $text, null, ['decision' => $decision->value]);
                // QA n2: the decision and its internal repair ticket commit together.
                app(ServiceTicketWorkflow::class)->openInternalRepair($row, $actor, $text);

                return $row;
            }

            $this->releaseHold($row, $actor);
            $row->fill([
                'status' => EquipmentStatus::WrittenOff,
                'manual_1c_reminder' => $decision === EquipmentTestDecision::WriteOff ? EquipmentManualTask::WriteOff : EquipmentManualTask::ReturnToSupplier,
                'manual_1c_done_at' => null,
                'manual_1c_done_by' => null,
            ])->save();

            $this->history->record($row, EquipmentStatus::Reserved, EquipmentStatus::WrittenOff, $actor, $text, null, ['decision' => $decision->value],
                $decision === EquipmentTestDecision::WriteOff ? DocumentHistoryEvent::WrittenOff : DocumentHistoryEvent::ReturnedToSupplier);

            return $row;
        });

        return $result->fresh();
    }

    /**
     * Resolve a serial conflict (spec screen 13): keep the owner, move it to the delivery's client (reason; the unit
     * is sold on that delivery with its warranty), or correct this unit's serial (reason; the delivery's serial then
     * becomes a new sold unit). Each is logged and clears the flag.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function resolveConflict(Equipment $unit, User $actor, string $resolution, ?string $reason = null, ?string $newSerial = null): Equipment
    {
        $this->authorizeManage($actor);

        return DB::transaction(function () use ($unit, $actor, $resolution, $reason, $newSerial): Equipment {
            $row = Equipment::withTrashed()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            $item = $row->serialConflictDeliveryItem()->with('delivery', 'orderItem.product')->first();

            if (! $row->hasSerialConflict()) {
                throw new TransitionNotAllowed(__('service.errors.no_conflict'));
            }

            $meta = ['resolution' => $resolution, 'kind' => $row->serial_conflict_kind->value, 'delivery' => $item?->delivery?->number];
            $clear = ['serial_conflict_kind' => null, 'serial_conflict_delivery_item_id' => null, 'serial_conflict_at' => null];

            switch ($resolution) {
                case 'keep':
                    $row->forceFill($clear)->save();
                    break;

                case 'move_owner':
                    $reason = self::required((string) $reason);

                    if ($item?->delivery === null || $row->trashed()) {
                        throw new TransitionNotAllowed(__('service.errors.conflict_delivery_gone'));
                    }

                    $soldOn = Carbon::parse($item->delivery->delivered_at->copy()->setTimezone((string) config('app.timezone'))->toDateString());
                    $from = $row->status;
                    $meta['from_company_id'] = $row->company_id;
                    $row->forceFill($clear + [
                        'company_id' => $item->delivery->company_id,
                        'delivery_item_id' => $item->id,
                        'status' => EquipmentStatus::Sold,
                        'sold_at' => $soldOn,
                        'warranty_until' => Equipment::warrantyEnd($row->product, $soldOn),
                    ])->save();
                    $this->history->record($row, $from, EquipmentStatus::Sold, $actor, $reason, null, $meta, DocumentHistoryEvent::ConflictResolved);

                    return $row;

                case 'correct_serial':
                    $reason = self::required((string) $reason);
                    $serial = self::serial($newSerial);
                    $meta['from_serial'] = $row->serial_number;
                    $meta['to_serial'] = $serial;

                    try {
                        $row->forceFill($clear + ['serial_number' => $serial])->save();
                    } catch (UniqueConstraintViolationException) {
                        throw TransitionNotAllowed::on('serial_number', __('service.errors.serial_exists', ['serial' => $serial]));
                    }

                    $deliveredSerial = $item?->serials()->where('product_id', $row->product_id)->first();

                    if ($item?->delivery !== null && $deliveredSerial !== null && $row->product !== null) {
                        $this->recordSale($item->delivery, $item, $row->product, $deliveredSerial->serial, $actor);
                    }
                    break;

                default:
                    throw new TransitionNotAllowed(__('service.errors.conflict_resolution_invalid'));
            }

            $this->history->event($row, $row->status, DocumentHistoryEvent::ConflictResolved, $actor, self::text($reason, 1000), null, $meta);

            return $row;
        });
    }

    /**
     * "1C da bajarildi" (C18, admin): the manual 1C task is done.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function markManualOneCDone(Equipment $unit, User $actor): Equipment
    {
        if (! Gate::forUser($actor)->allows('admin-only')) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($unit, $actor): Equipment {
            $row = Equipment::withTrashed()->whereKey($unit->id)->lockForUpdate()->firstOrFail();

            if (! $row->hasManualOneCTask()) {
                throw new TransitionNotAllowed(__('service.errors.no_manual_task'));
            }

            $row->forceFill(['manual_1c_done_at' => now(), 'manual_1c_done_by' => $actor->id])->save();
            $this->history->event($row, $row->status, DocumentHistoryEvent::ManualOneCDone, $actor, null, null, ['task' => $row->manual_1c_reminder->value]);

            return $row;
        });
    }

    /**
     * Hold a unit of our stock for a pre-sale test (review §1.3): status reserved and a 1-unit stock reservation of
     * its product, morphed to the ticket. The caller holds the unit locked.
     */
    public function holdForTest(Equipment $unit, ServiceTicket $ticket, ?int $warehouseId, ?User $actor): void
    {
        $from = $unit->status;
        $unit->forceFill(['status' => EquipmentStatus::Reserved])->save();

        if ($unit->product_id !== null && $warehouseId !== null) {
            $ticket->reservations()->create([
                'product_id' => $unit->product_id,
                'warehouse_id' => $warehouseId,
                'qty' => 1,
                'status' => ReservationStatus::Active,
                'created_by' => $actor?->id,
            ]);
        }

        $this->history->record($unit, $from, EquipmentStatus::Reserved, $actor, $ticket->number, $actor === null ? StatusChangeSource::System : null, ['ticket' => $ticket->number]);
    }

    /**
     * Release every active pre-sale hold reservation of the unit's tickets.
     */
    public function releaseHold(Equipment $unit, ?User $actor): void
    {
        $ticketIds = $unit->serviceTickets()->where('type', ServiceTicketType::PreSale)->pluck('id');

        StockReservation::query()
            ->where('reservable_type', (new ServiceTicket)->getMorphClass())
            ->whereIn('reservable_id', $ticketIds)
            ->where('status', ReservationStatus::Active)
            ->update(['status' => ReservationStatus::Released, 'updated_at' => now()]);
    }

    /**
     * A pre-sale ticket of this unit is still open (any status but closed / cancelled).
     */
    public static function hasOpenTest(Equipment $unit): bool
    {
        return $unit->serviceTickets()->where('type', ServiceTicketType::PreSale)->whereIn('status', ServiceTicketStatus::open())->exists();
    }

    private function flagConflict(Equipment $unit, DeliveryItem $item, SerialConflictKind $kind, ?User $actor, Delivery $delivery): Equipment
    {
        $unit->forceFill(['serial_conflict_kind' => $kind, 'serial_conflict_delivery_item_id' => $item->id, 'serial_conflict_at' => now()])->save();
        $this->history->event($unit, $unit->status, DocumentHistoryEvent::SerialConflict, $actor, $delivery->number, $actor === null ? StatusChangeSource::System : null, [
            'kind' => $kind->value,
            'delivery' => $delivery->number,
            'company_id' => $delivery->company_id,
        ]);

        return $unit;
    }

    /**
     * QA m2: an owner is an existing, approved, non-archived company the actor may see (investor-only companies are
     * hidden from users without investments.view). Never a raw database error.
     *
     * @throws TransitionNotAllowed
     */
    private static function validOwner(?int $companyId, User $actor): void
    {
        if ($companyId === null) {
            return;
        }

        $company = Company::query()->find($companyId);

        if ($company === null || ! $company->isRegistrationApproved() || ($company->isInvestorOnly() && ! $actor->can('investments.view'))) {
            throw TransitionNotAllowed::on('company_id', __('service.errors.unit_owner_invalid'));
        }
    }

    private function authorizeManage(User $actor): void
    {
        if (! $actor->can('equipment.manage')) {
            throw new AuthorizationException;
        }
    }

    private static function serial(mixed $value): string
    {
        $serial = trim((string) $value);

        if ($serial === '' || mb_strlen($serial) > 64) {
            throw TransitionNotAllowed::on('serial_number', __('service.errors.serial_invalid'));
        }

        return $serial;
    }

    private static function required(string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));
        }

        return mb_substr($text, 0, 1000);
    }

    private static function text(mixed $value, int $max): ?string
    {
        return filled($value) ? mb_substr(trim((string) $value), 0, $max) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        if ($value instanceof CarbonInterface) {
            return Carbon::parse($value->toDateString());
        }

        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
    }
}
