<?php

namespace App\Services\Documents;

use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentOrigin;
use App\Enums\EquipmentStatus;
use App\Enums\ExpenseAllocationMethod;
use App\Enums\GoodsReceiptExpenseType;
use App\Enums\GoodsReceiptRejectReason;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RegistrationStatus;
use App\Enums\ReservationStatus;
use App\Enums\ServiceTicketStatus;
use App\Jobs\NotifyAdminsOfGoodsReceiptApproval;
use App\Jobs\NotifyGoodsReceiptDecision;
use App\Models\Company;
use App\Models\DeliveryItemSerial;
use App\Models\DocumentSequence;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ServiceTicket;
use App\Models\StockReservation;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\User;
use App\Policies\GoodsReceiptPolicy;
use App\Policies\PriceAgreementPolicy;
use App\Services\OneC\GoodsReceiptExpenseSync;
use App\Services\OneC\GoodsReceiptSync;
use App\Services\ServiceTickets\ServiceTicketWorkflow;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The only writer of goods_receipts.status and of the PO's received statuses (S12 review §2.2, G15–G23, G30, G37 as
 * replaced by the addendum §1–§8; user D5, D6, B3, B5, Q13–Q19):
 *
 *   — → draft (create from an approved / sent / partially received PO; several open receipts per PO while open qty
 *   remains), draft → waiting (submit; a flag: submitted_at), waiting → draft (withdraw by the submitter or an admin;
 *   return by an admin with a comment), waiting → posted (approve by an admin, not their own unless sole admin),
 *   draft → deleted (not waiting), posted → cancelled (admin, reason).
 *
 * Quantities: accepted (qty_received) + rejected ≤ open = ordered − posted receipts − other open receipts (D5);
 * whole numbers for piece-like units; a rejected qty needs a reason. Serialized products need one serial per accepted
 * unit before submit (D6), unique per product + normalised serial within the receipt and against the equipment
 * register. Approving re-checks all of it under the locks (PO → PO lines → receipt → lines), stores each expense's
 * allocation (ReceiptExpenseAllocator), creates the equipment rows, re-derives the PO status from posted receipts and
 * queues the receipt, then its expenses, for 1C. Cancelling removes the units, keeps the expenses with cancelled_at and
 * re-derives the PO; nothing goes to 1C (C6). Every method authorises through GoodsReceiptPolicy on the locked rows.
 */
class GoodsReceiptWorkflow
{
    private const MAX_SERIAL = 64;

    private const MAX_WARRANTY_MONTHS = 120;

    public function __construct(
        private StatusRecorder $history,
        private ReceiptExpenseAllocator $allocator,
        private GoodsReceiptSync $oneC,
        private GoodsReceiptExpenseSync $expenseSync,
    ) {}

    /**
     * "Receive goods": a new draft for $purchaseOrder. Without $lines every PO line with open qty is prefilled with
     * it (accepted = open, new condition).
     *
     * @param  array{received_at?: CarbonInterface|string|null, supplier_delivery_note?: ?string, notes?: ?string}  $header
     * @param  list<array<string, mixed>>|null  $lines  see validatedLines()
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function create(PurchaseOrder $purchaseOrder, User $actor, array $header = [], ?array $lines = null): GoodsReceipt
    {
        return DB::transaction(function () use ($purchaseOrder, $actor, $header, $lines): GoodsReceipt {
            $po = $this->lockPurchaseOrder($purchaseOrder);
            Gate::forUser($actor)->authorize('create', [GoodsReceipt::class, $po]);
            $poItems = $this->lockPurchaseOrderItems($po);
            $open = $this->openQuantities($po, $poItems, null);

            if (array_sum($open) <= 0) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.nothing_open'));
            }

            $lines ??= $poItems->filter(fn (PurchaseOrderItem $item): bool => ($open[$item->id] ?? 0) > 0)
                ->map(fn (PurchaseOrderItem $item): array => ['purchase_order_item_id' => $item->id, 'qty_received' => Quantity::fromMilli($open[$item->id])])
                ->values()->all();

            $receipt = GoodsReceipt::create([
                'number' => DocumentSequence::next('goods_receipt'),
                'status' => GoodsReceiptStatus::Draft,
                'company_id' => $po->company_id,
                'manager_id' => $actor->id,
                'created_by' => $actor->id,
                'purchase_order_id' => $po->id,
                'warehouse_id' => $po->warehouse_id,
                'received_by' => $actor->id,
                'received_at' => self::receivedAt($header['received_at'] ?? null),
                'supplier_delivery_note' => self::text($header['supplier_delivery_note'] ?? null, 64),
                'notes' => self::text($header['notes'] ?? null, 5000),
            ]);

            $this->writeLines($receipt, $this->validatedLines($po, $poItems, $open, $lines, false));
            $this->history->record($receipt, null, GoodsReceiptStatus::Draft, $actor, null, null, ['purchase_order' => $po->number]);

            return $receipt->load('items');
        });
    }

    /**
     * Change a draft that isn't waiting: header keys given, and the lines when $lines is not null (replaced).
     *
     * @param  array{received_at?: CarbonInterface|string|null, supplier_delivery_note?: ?string, notes?: ?string}  $header
     * @param  list<array<string, mixed>>|null  $lines
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function update(GoodsReceipt $receipt, User $actor, array $header, ?array $lines = null): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $actor, $header, $lines): GoodsReceipt {
            [$po, $poItems, $row] = $this->lockAll($receipt);
            $this->expectEditableDraft($row);
            Gate::forUser($actor)->authorize('update', $row);

            $row->fill([
                ...(array_key_exists('received_at', $header) ? ['received_at' => self::receivedAt($header['received_at'])] : []),
                ...(array_key_exists('supplier_delivery_note', $header) ? ['supplier_delivery_note' => self::text($header['supplier_delivery_note'], 64)] : []),
                ...(array_key_exists('notes', $header) ? ['notes' => self::text($header['notes'], 5000)] : []),
            ])->save();

            if ($lines !== null) {
                $validated = $this->validatedLines($po, $poItems, $this->openQuantities($po, $poItems, $row), $lines, false);
                $row->items()->delete();
                $this->writeLines($row, $validated);
            }

            $row->touch();

            return $row->load('items');
        });
    }

    /**
     * Soft-delete a draft that isn't waiting (withdraw first); its qty is open on the PO again.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function delete(GoodsReceipt $receipt, User $actor): void
    {
        DB::transaction(function () use ($receipt, $actor): void {
            [, , $row] = $this->lockAll($receipt);
            $this->expectEditableDraft($row);
            Gate::forUser($actor)->authorize('delete', $row);

            $this->history->event($row, GoodsReceiptStatus::Draft, DocumentHistoryEvent::Deleted, $actor);
            $row->delete();
        });
    }

    /**
     * Draft → waiting for approval: something counted, qty within the open qty, serials complete and unique, the
     * received date not in the future. Every other admin with Telegram is told.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function submit(GoodsReceipt $receipt, User $actor): GoodsReceipt
    {
        $submitted = DB::transaction(function () use ($receipt, $actor): GoodsReceipt {
            [$po, $poItems, $row] = $this->lockAll($receipt);
            $this->expectEditableDraft($row);
            Gate::forUser($actor)->authorize('submit', $row);
            $this->expectReceivable($po);
            $this->checkReadyToPost($po, $poItems, $row);

            $row->fill(['submitted_by' => $actor->id, 'submitted_at' => now(), 'returned_by' => null, 'returned_at' => null, 'return_comment' => null])->save();
            $this->history->event($row, GoodsReceiptStatus::Draft, DocumentHistoryEvent::SubmittedForApproval, $actor, null, null, self::countsMeta($row));

            return $row;
        });

        NotifyAdminsOfGoodsReceiptApproval::dispatch($submitted->id);

        return $submitted;
    }

    /**
     * Waiting → draft by its submitter (or an admin), before approval.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function withdraw(GoodsReceipt $receipt, User $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $actor): GoodsReceipt {
            [, , $row] = $this->lockAll($receipt);
            $this->expectWaiting($row);
            Gate::forUser($actor)->authorize('withdraw', $row);

            $row->fill(['submitted_by' => null, 'submitted_at' => null])->save();
            $this->history->event($row, GoodsReceiptStatus::Draft, DocumentHistoryEvent::Withdrawn, $actor);

            return $row;
        });
    }

    /**
     * Waiting → draft by an admin with a required comment ("count again"); expenses entered so far stay. The
     * submitter is told.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function returnToDraft(GoodsReceipt $receipt, User $actor, string $comment): GoodsReceipt
    {
        $comment = self::reason($comment);

        $result = DB::transaction(function () use ($receipt, $actor, $comment): array {
            [, , $row] = $this->lockAll($receipt);
            $this->expectWaiting($row);
            Gate::forUser($actor)->authorize('returnToDraft', $row);
            $submitter = $row->submitted_by;

            $row->fill(['submitted_by' => null, 'submitted_at' => null, 'returned_by' => $actor->id, 'returned_at' => now(), 'return_comment' => $comment])->save();
            $this->history->event($row, GoodsReceiptStatus::Draft, DocumentHistoryEvent::Returned, $actor, $comment);

            return [$row, $submitter];
        });

        $this->notify($result[0], $result[1], $actor, 'returned', $comment);

        return $result[0];
    }

    /**
     * Waiting → posted by an admin (not their own unless sole admin, then self_approved): everything re-checked under
     * the locks, each expense's split stored, equipment rows created, the PO re-derived, the receipt and its expenses
     * queued for 1C, the submitter told. Nothing accepted = approvable only without expenses, never sent to 1C.
     *
     * @return array{receipt: GoodsReceipt, warnings: list<string>}
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function approve(GoodsReceipt $receipt, User $actor): array
    {
        $result = DB::transaction(function () use ($receipt, $actor): array {
            [$po, $poItems, $row] = $this->lockAll($receipt);
            $this->expectWaiting($row);
            $response = Gate::forUser($actor)->inspect('approve', $row);

            if ($response->denied() && Gate::forUser($actor)->allows('decide', $row)) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.own_receipt'));
            }

            $response->authorize();
            $this->expectReceivable($po);
            $items = $this->checkReadyToPost($po, $poItems, $row);
            $accepted = $items->contains(fn (GoodsReceiptItem $item): bool => Quantity::milli($item->qty_received) > 0);
            $expenses = $row->expenses()->active()->get();

            if (! $accepted && $expenses->isNotEmpty()) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.expenses_nothing_accepted'));
            }

            $allocations = $expenses->mapWithKeys(fn (GoodsReceiptExpense $expense): array => [$expense->id => $this->allocator->allocate($expense, $items)]);
            $warnings = self::mixedUnitsWarning($expenses, $items);

            foreach ($expenses as $expense) {
                $expense->allocations()->delete();

                foreach ($allocations[$expense->id] as $allocation) {
                    $expense->allocations()->create(collect($allocation)->except('purchase_order_item_id')->all());
                }
            }

            $created = $this->createEquipment($row, $items);
            $units = count($created);
            $self = $row->isOwnedBy($actor);

            $row->fill([
                'status' => GoodsReceiptStatus::Posted,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'self_approved' => $self,
            ])->save();

            $this->history->record($row, GoodsReceiptStatus::Draft, GoodsReceiptStatus::Posted, $actor, null, null, [
                ...self::countsMeta($row),
                'serials' => $units ?: null,
                'expenses' => $expenses->map(fn (GoodsReceiptExpense $expense): array => ['type' => $expense->type->value, 'amount' => (float) $expense->amount, 'method' => $expense->allocation_method->value])->values()->all() ?: null,
                'self_approved' => $self ?: null,
            ], $self ? DocumentHistoryEvent::SelfApproved : DocumentHistoryEvent::Approved);

            // S14 R2: one pre-sale test per used / refurbished unit; the unit is held until it passes.
            app(ServiceTicketWorkflow::class)->openPreSaleForReceipt($row, $created, $actor);
            $this->derivePurchaseOrder($po, $poItems, $actor, $row, DocumentHistoryEvent::ReceiptPosted);
            // S13 U1: a prepaid supplier invoice on this PO is matched again now that goods arrived.
            app(SupplierInvoiceWorkflow::class)->recheckPrepaid($po);
            $this->oneC->markApproved($row, $accepted);

            foreach ($expenses as $expense) {
                $this->expenseSync->markApproved($expense);
            }

            return ['receipt' => $row, 'warnings' => $warnings, 'submitter' => $row->submitted_by];
        });

        $this->notify($result['receipt'], $result['submitter'], $actor, 'approved');

        return ['receipt' => $result['receipt']->load('items'), 'warnings' => $result['warnings']];
    }

    /**
     * Posted → cancelled (admin, reason): refused while any of its units left our stock (sold, reserved, …) or a
     * supplier invoice line is matched to it. The units are hard-deleted (their serials can be entered again), the
     * expenses kept with cancelled_at, the PO re-derived (a closed PO stays closed). Never sent to 1C:
     * needsManualOneCCancel() reminds staff when 1C had the receipt or an expense.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function cancel(GoodsReceipt $receipt, User $actor, string $reason): GoodsReceipt
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($receipt, $actor, $reason): GoodsReceipt {
            [$po, $poItems, $row] = $this->lockAll($receipt);

            if (! $row->isPosted()) {
                throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $row->status->label()]));
            }

            Gate::forUser($actor)->authorize('cancel', $row);
            $itemIds = $row->items()->pluck('id');
            $units = Equipment::query()->whereIn('goods_receipt_item_id', $itemIds)->lockForUpdate()->get();
            // S14 R2: a unit held only by the pre-sale test this receipt opened, still untouched (new), doesn't block
            // the cancel; that test is cancelled with it.
            $autoTests = ServiceTicket::query()->where('source_goods_receipt_id', $row->id)->whereIn('equipment_id', $units->pluck('id'))
                ->where('status', ServiceTicketStatus::New)->lockForUpdate()->get()->keyBy('equipment_id');
            $gone = $units->filter(fn (Equipment $unit): bool => $unit->status !== EquipmentStatus::InStock
                && ! ($unit->status === EquipmentStatus::Reserved && $autoTests->has($unit->id) && $unit->test_failed_at === null));

            if ($gone->isNotEmpty()) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.cancel_units_gone', ['serials' => $gone->pluck('serial_number')->implode(', ')]));
            }

            // S14 review §6.1 (QA M2): a unit a ticket (other than its untouched auto test) or a delivery refers to, or
            // one with a register history of its own (tested, returned to stock, a conflict), is never deleted.
            $linked = $units->filter(fn (Equipment $unit): bool => $unit->delivery_item_id !== null
                || $unit->serial_conflict_delivery_item_id !== null
                || $unit->tested_at !== null || $unit->test_failed_at !== null || (int) $unit->stock_returns > 0
                || $unit->serviceTickets()->whereKeyNot($autoTests->get($unit->id)?->id ?? '')->exists()
                || $unit->usedInServiceItems()->exists()
                || DeliveryItemSerial::query()->where('product_id', $unit->product_id)->where('serial_normalized', $unit->serial_normalized)->exists());

            if ($linked->isNotEmpty()) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.cancel_units_linked', ['serials' => $linked->pluck('serial_number')->implode(', ')]));
            }

            if ($this->cancelLeavesOverInvoiced($row)) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.cancel_invoiced'));
            }

            foreach ($autoTests as $test) {
                StockReservation::query()->where('reservable_type', $test->getMorphClass())->where('reservable_id', $test->id)
                    ->where('status', ReservationStatus::Active)->update(['status' => ReservationStatus::Released, 'updated_at' => now()]);
                $test->forceFill(['status' => ServiceTicketStatus::Cancelled, 'cancelled_at' => now()])->save();
                $this->history->record($test, ServiceTicketStatus::New, ServiceTicketStatus::Cancelled, $actor, $reason, null, ['receipt_cancelled' => $row->number]);
            }

            $units->each(fn (Equipment $unit) => $unit->forceDelete());
            $expenses = $row->expenses()->active()->get();

            foreach ($expenses as $expense) {
                $expense->forceFill([
                    'cancelled_at' => now(),
                    'sync_state' => filled($expense->external_1c_id) ? $expense->sync_state : null,
                    'sync_next_attempt_at' => null,
                ])->save();
            }

            $row->fill([
                'status' => GoodsReceiptStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'sync_state' => filled($row->external_1c_id) ? $row->sync_state : null,
                'sync_next_attempt_at' => null,
            ])->save();

            $this->history->record($row, GoodsReceiptStatus::Posted, GoodsReceiptStatus::Cancelled, $actor, $reason, null, array_filter([
                'serials' => $units->pluck('serial_number')->all() ?: null,
                'expenses' => $expenses->map(fn (GoodsReceiptExpense $expense): array => ['id' => $expense->id, 'type' => $expense->type->value, 'amount' => (float) $expense->amount, 'external_1c_number' => $expense->external_1c_number])->values()->all() ?: null,
                'in_1c' => filled($row->external_1c_id) ?: null,
            ]) ?: null);

            $this->derivePurchaseOrder($po, $poItems, $actor, $row, DocumentHistoryEvent::ReceiptCancelled);
            app(SupplierInvoiceWorkflow::class)->recheckPrepaid($po);

            return $row;
        });
    }

    /**
     * Add an expense to a waiting receipt (admin, Q18). Returns the warnings (never blocking): blocked provider,
     * provider not in 1C, the same provider + document no. on another approved receipt, qty split over mixed units.
     *
     * @param  array<string, mixed>  $input  see expenseValues()
     * @return array{expense: GoodsReceiptExpense, warnings: list<string>}
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function addExpense(GoodsReceipt $receipt, User $actor, array $input): array
    {
        return DB::transaction(function () use ($receipt, $actor, $input): array {
            $row = $this->lockForExpenses($receipt, $actor);
            [$values, $warnings] = $this->expenseValues($row, $input, null);
            $expense = $row->expenses()->create([...$values, 'created_by' => $actor->id, 'updated_by' => $actor->id]);

            return ['expense' => $expense, 'warnings' => $warnings];
        });
    }

    /**
     * @param  array<string, mixed>  $input  see expenseValues()
     * @return array{expense: GoodsReceiptExpense, warnings: list<string>}
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function updateExpense(GoodsReceiptExpense $expense, User $actor, array $input): array
    {
        return DB::transaction(function () use ($expense, $actor, $input): array {
            $row = $this->lockForExpenses($expense->goodsReceipt()->firstOrFail(), $actor);
            $locked = $row->expenses()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            [$values, $warnings] = $this->expenseValues($row, $input, $locked);
            $locked->update([...$values, 'updated_by' => $actor->id]);

            return ['expense' => $locked, 'warnings' => $warnings];
        });
    }

    /**
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function deleteExpense(GoodsReceiptExpense $expense, User $actor): void
    {
        DB::transaction(function () use ($expense, $actor): void {
            $row = $this->lockForExpenses($expense->goodsReceipt()->firstOrFail(), $actor);
            $row->expenses()->whereKey($expense->id)->delete();
        });
    }

    /**
     * Open qty per PO line (thousandths), excluding $own: ordered − accepted on posted receipts − (accepted + rejected)
     * on other draft / waiting receipts (addendum §1).
     *
     * @param  Collection<int, PurchaseOrderItem>  $poItems
     * @return array<int, int>
     */
    public function openQuantities(PurchaseOrder $purchaseOrder, Collection $poItems, ?GoodsReceipt $own): array
    {
        $rows = GoodsReceiptItem::query()
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_items.goods_receipt_id')
            ->where('goods_receipts.purchase_order_id', $purchaseOrder->id)
            ->whereNull('goods_receipts.deleted_at')
            ->whereIn('goods_receipts.status', [GoodsReceiptStatus::Posted->value, GoodsReceiptStatus::Draft->value])
            ->when($own !== null, fn ($query) => $query->where('goods_receipts.id', '!=', $own->id))
            ->get(['goods_receipt_items.purchase_order_item_id', 'goods_receipt_items.qty_received', 'goods_receipt_items.qty_rejected', 'goods_receipts.status']);

        $used = [];

        foreach ($rows as $row) {
            $milli = Quantity::milli($row->qty_received) + ($row->status === GoodsReceiptStatus::Draft->value ? Quantity::milli($row->qty_rejected) : 0);
            $used[$row->purchase_order_item_id] = ($used[$row->purchase_order_item_id] ?? 0) + $milli;
        }

        return $poItems->mapWithKeys(fn (PurchaseOrderItem $item): array => [$item->id => max(0, Quantity::milli($item->qty) - ($used[$item->id] ?? 0))])->all();
    }

    /**
     * Admins' badge: receipts waiting for approval; 0 for anyone who can't approve.
     */
    public static function waitingCount(User $user): int
    {
        return $user->can('goods-receipts.approve') ? GoodsReceipt::query()->waitingForApproval()->count() : 0;
    }

    /**
     * Whether $user would self-approve this receipt (the only admin and its creator / submitter).
     */
    public static function isSelfApproval(GoodsReceipt $receipt, User $user): bool
    {
        return $receipt->isOwnedBy($user) && PriceAgreementPolicy::isSoleAdmin($user);
    }

    /**
     * Received date + time more than the configured days back: warn (the 1C period may be closed, G20a).
     */
    public static function backdatedWarning(GoodsReceipt $receipt): ?string
    {
        $days = (int) config('crm.purchase_orders.receipt_backdate_warning_days', 7);

        return $receipt->received_at !== null && $receipt->received_at->lt(now()->subDays($days))
            ? __('goods_receipts.warnings.backdated', ['days' => $days])
            : null;
    }

    /**
     * S13 review §3 side rule: cancelling would leave a PO line with more billed on committed supplier invoices than
     * accepted on the remaining posted receipts (prepaid invoices count once their goods arrived), or an invoice line
     * billing one of this receipt's expenses. Called under the PO-line locks.
     */
    private function cancelLeavesOverInvoiced(GoodsReceipt $receipt): bool
    {
        if (SupplierInvoiceItem::query()->whereIn('goods_receipt_expense_id', $receipt->expenses()->pluck('id'))
            ->whereHas('supplierInvoice', fn ($query) => $query->committed())->exists()) {
            return true;
        }

        $poItemIds = $receipt->items->pluck('purchase_order_item_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $matcher = app(SupplierInvoiceMatcher::class);
        $received = $matcher->receivedQuantities($poItemIds);
        $billed = SupplierInvoiceItem::query()
            ->join('supplier_invoices', 'supplier_invoices.id', '=', 'supplier_invoice_items.supplier_invoice_id')
            ->whereIn('supplier_invoice_items.purchase_order_item_id', $poItemIds)
            ->whereIn('supplier_invoices.status', array_map(fn ($status) => $status->value, SupplierInvoice::COMMITTED_STATUSES))
            ->whereNull('supplier_invoices.deleted_at')
            ->where(fn ($query) => $query->where('supplier_invoices.is_prepayment', false)->orWhereNotNull('supplier_invoices.goods_received_at'))
            ->groupBy('supplier_invoice_items.purchase_order_item_id')
            ->selectRaw('supplier_invoice_items.purchase_order_item_id as item_id, SUM(supplier_invoice_items.qty) as qty')
            ->pluck('qty', 'item_id');

        foreach ($receipt->items as $item) {
            $id = (int) $item->purchase_order_item_id;
            $left = ($received[$id] ?? 0) - Quantity::milli($item->qty_received);

            if (Quantity::milli($billed[$id] ?? 0) > $left) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lock PO → PO lines → receipt → receipt lines (the order every receipt change uses).
     *
     * @return array{0: PurchaseOrder, 1: Collection<int, PurchaseOrderItem>, 2: GoodsReceipt}
     */
    private function lockAll(GoodsReceipt $receipt): array
    {
        $purchaseOrderId = GoodsReceipt::withTrashed()->whereKey($receipt->getKey())->value('purchase_order_id');
        $po = PurchaseOrder::query()->whereKey($purchaseOrderId)->lockForUpdate()->first();

        if ($po === null) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.gone'));
        }

        $poItems = $this->lockPurchaseOrderItems($po);
        $row = GoodsReceipt::query()->whereKey($receipt->getKey())->lockForUpdate()->first();

        if ($row === null) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.gone'));
        }

        $items = GoodsReceiptItem::query()->where('goods_receipt_id', $row->id)->orderBy('id')->lockForUpdate()->get()->sortBy('line_no')->values();
        $items->each(fn (GoodsReceiptItem $item) => $item->setRelation('purchaseOrderItem', $poItems->firstWhere('id', $item->purchase_order_item_id)));
        $items->load('product');
        $row->setRelation('items', $items);

        return [$po, $poItems, $row];
    }

    private function lockPurchaseOrder(PurchaseOrder $purchaseOrder): PurchaseOrder
    {
        $po = PurchaseOrder::query()->whereKey($purchaseOrder->getKey())->lockForUpdate()->first();

        if ($po === null) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.gone'));
        }

        return $po;
    }

    /**
     * @return Collection<int, PurchaseOrderItem>
     */
    private function lockPurchaseOrderItems(PurchaseOrder $purchaseOrder): Collection
    {
        $items = PurchaseOrderItem::query()->where('purchase_order_id', $purchaseOrder->id)->orderBy('id')->lockForUpdate()->get()->sortBy('line_no')->values();
        $items->load('product');

        return $items;
    }

    private function lockForExpenses(GoodsReceipt $receipt, User $actor): GoodsReceipt
    {
        [, , $row] = $this->lockAll($receipt);
        $this->expectWaiting($row);
        Gate::forUser($actor)->authorize('manageExpenses', $row);

        return $row;
    }

    private function expectReceivable(PurchaseOrder $po): void
    {
        if (! in_array($po->status, GoodsReceiptPolicy::RECEIVABLE, true)) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.po_not_receivable', ['status' => $po->status->label()]));
        }
    }

    private function expectEditableDraft(GoodsReceipt $row): void
    {
        if (! $row->isDraft()) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $row->status->label()]));
        }

        if ($row->isWaiting()) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.waiting_read_only'));
        }
    }

    private function expectWaiting(GoodsReceipt $row): void
    {
        if (! $row->isDraft()) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $row->status->label()]));
        }

        if (! $row->isWaiting()) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.not_waiting'));
        }
    }

    /**
     * Submit / approve checks on the locked receipt: something counted, received date not future, every line within
     * the open qty, serialized lines with exactly one valid unique serial per accepted unit.
     *
     * @param  Collection<int, PurchaseOrderItem>  $poItems
     * @return Collection<int, GoodsReceiptItem>
     */
    private function checkReadyToPost(PurchaseOrder $po, Collection $poItems, GoodsReceipt $row): Collection
    {
        $items = $row->items;

        if ($items->every(fn (GoodsReceiptItem $item): bool => Quantity::milli($item->qty_received) + Quantity::milli($item->qty_rejected) === 0)) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.nothing_counted'));
        }

        if ($row->received_at === null || $row->received_at->gt(now()->addMinute())) {
            throw TransitionNotAllowed::on('received_at', __('goods_receipts.errors.future_date'));
        }

        $this->validatedLines($po, $poItems, $this->openQuantities($po, $poItems, $row), $items->map(fn (GoodsReceiptItem $item): array => [
            'purchase_order_item_id' => $item->purchase_order_item_id,
            'qty_received' => $item->qty_received,
            'qty_rejected' => $item->qty_rejected,
            'reject_reason_code' => $item->reject_reason_code?->value,
            'reject_reason_text' => $item->reject_reason_text,
            'condition' => $item->condition?->value,
            'supplier_warranty_months' => $item->supplier_warranty_months,
            'serials' => $item->serialList(),
        ])->all(), true);

        return $items;
    }

    /**
     * One validated row per input line (line_no in the PO's order). A line: purchase_order_item_id, qty_received,
     * qty_rejected (0), reject_reason_code / reject_reason_text (when rejected), condition (new), supplier_warranty_months
     * (null), serials (list). $complete = serials must cover every accepted unit (submit / approve).
     *
     * @param  Collection<int, PurchaseOrderItem>  $poItems
     * @param  array<int, int>  $open
     * @param  list<array<string, mixed>>  $input
     * @return list<array<string, mixed>>
     */
    private function validatedLines(PurchaseOrder $po, Collection $poItems, array $open, array $input, bool $complete): array
    {
        $rows = [];
        $seenSerials = [];

        foreach ($input as $line) {
            $poItem = $poItems->firstWhere('id', (int) ($line['purchase_order_item_id'] ?? 0));

            if ($poItem === null) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.line_not_in_po'));
            }

            $no = (int) $poItem->line_no;

            if (isset($rows[$poItem->id])) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.line_twice', ['line' => $no]));
            }

            $at = fn (string $part, callable $check): mixed => self::on("line:{$poItem->id}:{$part}", $check);
            $received = $at('qty_received', fn (): int => self::qty($line['qty_received'] ?? 0, $poItem, $no));
            $rejected = $at('qty_rejected', fn (): int => self::qty($line['qty_rejected'] ?? 0, $poItem, $no));

            if ($received + $rejected > ($open[$poItem->id] ?? 0)) {
                throw TransitionNotAllowed::on("line:{$poItem->id}:qty_received", __('goods_receipts.errors.over_open', [
                    'line' => $no,
                    'open' => OfferDocument::quantity(Quantity::fromMilli($open[$poItem->id] ?? 0)),
                    'unit' => Product::unitLabel($poItem->unit),
                ]));
            }

            [$reasonCode, $reasonText] = $rejected > 0 ? $at('reason', fn (): array => self::rejectReason($line, $no)) : [null, null];
            $condition = EquipmentCondition::tryFrom((string) ($line['condition'] ?? 'new'))
                ?? throw TransitionNotAllowed::on("line:{$poItem->id}:condition", __('goods_receipts.errors.bad_condition', ['line' => $no]));
            $warranty = $at('warranty', fn (): ?int => self::warranty($line['supplier_warranty_months'] ?? null, $no));
            $serials = $at('serials', fn (): array => $this->validatedSerials($poItem, $received, (array) ($line['serials'] ?? []), $complete, $no, $seenSerials));

            $rows[$poItem->id] = [
                'line_no' => $no,
                'purchase_order_item_id' => $poItem->id,
                'product_id' => $poItem->product_id,
                'qty_received' => Quantity::fromMilli($received),
                'qty_rejected' => Quantity::fromMilli($rejected),
                'reject_reason_code' => $reasonCode,
                'reject_reason_text' => $reasonText,
                'condition' => $condition,
                'supplier_warranty_months' => $warranty,
                'serials' => $serials === [] ? null : $serials,
            ];
        }

        if ($rows === [] && $complete) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.nothing_counted'));
        }

        foreach ($rows as $row) {
            if ($row['product_id'] === null) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.product_gone', ['line' => $row['line_no']]));
            }
        }

        return array_values(collect($rows)->sortBy('line_no')->all());
    }

    /**
     * D6 / G22: serials only on serialized products; trimmed, ≤ 64 characters, at most one per accepted unit (exactly one
     * when $complete), unique per product + normalised serial within the receipt and against the equipment register.
     *
     * @param  list<mixed>  $input
     * @param  array<string, true>  $seen
     * @return list<string>
     */
    private function validatedSerials(PurchaseOrderItem $poItem, int $receivedMilli, array $input, bool $complete, int $no, array &$seen): array
    {
        $serials = array_values(array_filter(array_map(fn (mixed $serial): string => trim((string) $serial), $input), fn (string $serial): bool => $serial !== ''));
        $serialized = (bool) $poItem->product?->is_serialized;

        if (! $serialized) {
            if ($serials !== []) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.serials_not_serialized', ['line' => $no]));
            }

            return [];
        }

        if ($receivedMilli % 1000 !== 0) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.whole_qty', ['line' => $no, 'unit' => Product::unitLabel($poItem->unit)]));
        }

        $units = intdiv($receivedMilli, 1000);

        if (count($serials) > $units) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.serials_too_many', ['line' => $no, 'count' => count($serials), 'qty' => $units]));
        }

        if ($complete && count($serials) < $units) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.serials_missing', ['line' => $no, 'count' => count($serials), 'qty' => $units]));
        }

        foreach ($serials as $serial) {
            if (mb_strlen($serial) > self::MAX_SERIAL) {
                throw TransitionNotAllowed::on("serial:{$poItem->id}:{$serial}", __('goods_receipts.errors.serial_too_long', ['serial' => $serial]));
            }

            $key = $poItem->product_id.'|'.Equipment::normalizeSerial($serial);

            if (isset($seen[$key])) {
                throw TransitionNotAllowed::on("serial:{$poItem->id}:{$serial}", __('goods_receipts.errors.serial_duplicate', ['serial' => $serial]));
            }

            $seen[$key] = true;
            $existing = Equipment::withTrashed()->where('product_id', $poItem->product_id)->where('serial_normalized', Equipment::normalizeSerial($serial))->with('goodsReceiptItem.goodsReceipt')->first();

            if ($existing !== null) {
                throw TransitionNotAllowed::on("serial:{$poItem->id}:{$serial}", __('goods_receipts.errors.serial_taken', [
                    'serial' => $serial,
                    'number' => $existing->goodsReceiptItem?->goodsReceipt?->number ?? '—',
                    'status' => $existing->status?->value ?? '—',
                ]));
            }
        }

        return $serials;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function writeLines(GoodsReceipt $receipt, array $lines): void
    {
        foreach ($lines as $line) {
            $receipt->items()->create($line);
        }
    }

    /**
     * Equipment rows for every serial of the posted receipt (status in stock, its condition, supplier warranty =
     * received date + months; never the client warranty_months, C7). Returns the units created.
     *
     * @param  Collection<int, GoodsReceiptItem>  $items
     * @return list<Equipment>
     */
    private function createEquipment(GoodsReceipt $receipt, Collection $items): array
    {
        $created = [];

        foreach ($items as $item) {
            foreach ($item->serialList() as $serial) {
                try {
                    $created[] = DB::transaction(fn () => Equipment::create([
                        'product_id' => $item->product_id,
                        'serial_number' => $serial,
                        'serial_normalized' => Equipment::normalizeSerial($serial),
                        'goods_receipt_item_id' => $item->id,
                        'condition' => $item->condition ?? EquipmentCondition::New,
                        'status' => EquipmentStatus::InStock,
                        'origin' => EquipmentOrigin::Receipt,
                        'supplier_warranty_until' => $item->supplier_warranty_months === null ? null : $receipt->received_at->copy()->setTimezone(config('app.timezone'))->addMonths($item->supplier_warranty_months)->toDateString(),
                    ]));
                } catch (UniqueConstraintViolationException) {
                    throw new TransitionNotAllowed(__('goods_receipts.errors.serial_taken', ['serial' => $serial, 'number' => '—', 'status' => '—']));
                }
            }
        }

        return $created;
    }

    /**
     * Re-derive the PO from posted receipts only: every line fully accepted → received; some → partially received;
     * none → sent (or approved if never sent). A closed or cancelled PO keeps its status. Approving a receipt on a PO
     * never marked sent implies it was sent (sent_at set, logged). The PO's history gets receipt_posted /
     * receipt_cancelled with the receipt number.
     *
     * @param  Collection<int, PurchaseOrderItem>  $poItems
     */
    private function derivePurchaseOrder(PurchaseOrder $po, Collection $poItems, User $actor, GoodsReceipt $receipt, DocumentHistoryEvent $event): void
    {
        $from = $po->status;
        $meta = ['receipt' => $receipt->number];

        if (! in_array($from, [PurchaseOrderStatus::Received, ...GoodsReceiptPolicy::RECEIVABLE], true)) {
            $this->history->event($po, $from, $event, $actor, null, null, $meta);

            return;
        }

        $received = app(PurchaseOrderExpectations::class)->receivedQuantities([$po->id]);
        $all = $poItems->every(fn (PurchaseOrderItem $item): bool => ($received[$item->id] ?? 0) >= Quantity::milli($item->qty));
        $any = $poItems->contains(fn (PurchaseOrderItem $item): bool => ($received[$item->id] ?? 0) > 0);

        if ($event === DocumentHistoryEvent::ReceiptPosted && $po->sent_at === null) {
            $po->sent_at = now();
            $meta['sent_implied'] = true;
        }

        $to = match (true) {
            $all => PurchaseOrderStatus::Received,
            $any => PurchaseOrderStatus::PartiallyReceived,
            $po->sent_at !== null => PurchaseOrderStatus::Sent,
            default => PurchaseOrderStatus::Approved,
        };

        $po->status = $to;
        $po->save();

        if ($to === $from) {
            $this->history->event($po, $from, $event, $actor, null, null, $meta);
        } else {
            $this->history->record($po, $from, $to, $actor, null, null, $meta, $event);
        }
    }

    /**
     * Validated expense values (addendum §3–§5) and the warnings.
     *
     * @param  array{type?: mixed, type_text?: mixed, provider_company_id?: mixed, provider_name?: mixed, amount?: mixed, vat_rate?: mixed, allocation_method?: mixed, manual_shares?: array<int|string, mixed>|null, document_number?: mixed, document_date?: mixed}  $input
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function expenseValues(GoodsReceipt $receipt, array $input, ?GoodsReceiptExpense $current): array
    {
        $type = GoodsReceiptExpenseType::tryFrom((string) ($input['type'] ?? '')) ?? throw new TransitionNotAllowed(__('goods_receipts.errors.expense_type'));
        $typeText = self::text($input['type_text'] ?? null, 255);

        if ($type->needsText() && $typeText === null) {
            throw TransitionNotAllowed::on('expense:type_text', __('goods_receipts.errors.expense_type_text'));
        }

        $amount = $input['amount'] ?? null;

        if (! is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 9_999_999_999_999 || abs((float) $amount - round((float) $amount)) > 1e-9) {
            throw TransitionNotAllowed::on('expense:amount', __('goods_receipts.errors.expense_amount'));
        }

        $amount = (float) round((float) $amount);
        $vatRate = $input['vat_rate'] ?? 12;

        if (! is_numeric($vatRate) || ! in_array((float) $vatRate, array_map('floatval', (array) config('crm.purchase_orders.expense_vat_rates', [12, 0])), true)) {
            throw TransitionNotAllowed::on('expense:vat_rate', __('goods_receipts.errors.expense_vat'));
        }

        $method = ExpenseAllocationMethod::tryFrom((string) ($input['allocation_method'] ?? 'value')) ?? throw new TransitionNotAllowed(__('goods_receipts.errors.expense_method'));
        $warnings = [];
        [$providerId, $providerName] = $this->provider($input, $warnings);

        $documentNumber = self::text($input['document_number'] ?? null, 64);
        $documentDate = null;

        if (filled($input['document_date'] ?? null)) {
            try {
                $documentDate = Carbon::parse((string) $input['document_date'], config('app.timezone'))->startOfDay();
            } catch (Throwable) {
                throw TransitionNotAllowed::on('expense:document_date', __('goods_receipts.errors.bad_date'));
            }

            if ($documentDate->gt(today())) {
                throw TransitionNotAllowed::on('expense:document_date', __('goods_receipts.errors.expense_future_date'));
            }
        }

        $manual = null;

        if ($method === ExpenseAllocationMethod::Manual) {
            $manual = [];

            foreach ((array) ($input['manual_shares'] ?? []) as $poItemId => $share) {
                $share = is_string($share) ? preg_replace('/\s+/u', '', $share) : $share;

                if ($share === '' || $share === null) {
                    continue;
                }

                if (! is_numeric($share) || (float) $share < 0 || abs((float) $share - round((float) $share)) > 1e-9) {
                    throw TransitionNotAllowed::on('expense:manual_shares', __('goods_receipts.errors.manual_share'));
                }

                $manual[(int) $poItemId] = (int) round((float) $share);
            }
        }

        $values = [
            'type' => $type,
            'type_text' => $type->needsText() ? $typeText : null,
            'provider_company_id' => $providerId,
            'provider_name' => $providerName,
            'amount' => $amount,
            'vat_rate' => (float) $vatRate,
            'vat_amount' => DocumentTotals::line(1, $amount, 0, (float) $vatRate)['vat_amount'],
            'allocation_method' => $method,
            'manual_shares' => $manual,
            'document_number' => $documentNumber,
            'document_date' => $documentDate,
        ];

        // Refusals that also apply at approval: the split must work with the receipt as it is now.
        $this->allocator->allocate(new GoodsReceiptExpense($values), $receipt->items);

        if ($method === ExpenseAllocationMethod::Qty && $receipt->items->filter(fn (GoodsReceiptItem $item): bool => Quantity::milli($item->qty_received) > 0)->pluck('purchaseOrderItem.unit')->unique()->count() > 1) {
            $warnings[] = __('goods_receipts.warnings.mixed_units');
        }

        if ($providerId !== null && $documentNumber !== null) {
            $other = GoodsReceiptExpense::query()->where('provider_company_id', $providerId)->where('document_number', $documentNumber)
                ->whereNull('cancelled_at')->where('goods_receipt_id', '!=', $receipt->id)
                ->whereHas('goodsReceipt', fn ($query) => $query->where('status', GoodsReceiptStatus::Posted->value))
                ->with('goodsReceipt:id,number')->first();

            if ($other !== null) {
                $warnings[] = __('goods_receipts.warnings.same_document', ['number' => $other->goodsReceipt->number]);
            }
        }

        return [$values, $warnings];
    }

    /**
     * Exactly one of a CRM company (transport / other / supplier, approved, not archived; blocked = warning) or a
     * free-text name (addendum §5).
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $warnings
     * @return array{0: ?int, 1: ?string}
     */
    private function provider(array $input, array &$warnings): array
    {
        $companyId = filled($input['provider_company_id'] ?? null) ? (int) $input['provider_company_id'] : null;
        $name = self::text($input['provider_name'] ?? null, 255);

        if (($companyId === null) === ($name === null)) {
            throw TransitionNotAllowed::on('expense:provider', __('goods_receipts.errors.provider_one'));
        }

        if ($companyId === null) {
            return [null, $name];
        }

        $company = Company::withTrashed()->find($companyId);

        if ($company === null || ! ($company->is_transport || $company->is_other || $company->is_supplier)
            || $company->trashed() || $company->registration_status !== RegistrationStatus::Approved) {
            throw TransitionNotAllowed::on('expense:provider', __('goods_receipts.errors.provider_invalid'));
        }

        if ($company->status === CompanyStatus::Blocked) {
            $warnings[] = __('goods_receipts.warnings.provider_blocked', ['name' => $company->displayName()]);
        }

        if (blank($company->external_1c_id)) {
            $warnings[] = __('goods_receipts.warnings.provider_not_in_1c', ['name' => $company->displayName()]);
        }

        return [$company->id, null];
    }

    /**
     * @param  Collection<int, GoodsReceiptExpense>  $expenses
     * @param  Collection<int, GoodsReceiptItem>  $items
     * @return list<string>
     */
    private static function mixedUnitsWarning(Collection $expenses, Collection $items): array
    {
        $byQty = $expenses->contains(fn (GoodsReceiptExpense $expense): bool => $expense->allocation_method === ExpenseAllocationMethod::Qty);
        $units = $items->filter(fn (GoodsReceiptItem $item): bool => Quantity::milli($item->qty_received) > 0)->pluck('purchaseOrderItem.unit')->unique();

        return $byQty && $units->count() > 1 ? [__('goods_receipts.warnings.mixed_units')] : [];
    }

    /**
     * @return array{accepted: float, rejected: float, lines: int}
     */
    private static function countsMeta(GoodsReceipt $receipt): array
    {
        return [
            'accepted' => Quantity::fromMilli($receipt->items->sum(fn (GoodsReceiptItem $item): int => Quantity::milli($item->qty_received))),
            'rejected' => Quantity::fromMilli($receipt->items->sum(fn (GoodsReceiptItem $item): int => Quantity::milli($item->qty_rejected))),
            'lines' => $receipt->items->count(),
        ];
    }

    private function notify(GoodsReceipt $receipt, ?int $submitterId, User $actor, string $decision, ?string $comment = null): void
    {
        if ($submitterId === null || $submitterId === $actor->id) {
            return;
        }

        NotifyGoodsReceiptDecision::dispatch($receipt->id, $submitterId, $decision, $comment);
    }

    /**
     * Run $check; an error it raises without a field gets $field (S12 review M3: the screen links the error to it).
     *
     * @template T
     *
     * @param  callable(): T  $check
     * @return T
     */
    private static function on(string $field, callable $check): mixed
    {
        try {
            return $check();
        } catch (TransitionNotAllowed $exception) {
            $exception->field ??= $field;

            throw $exception;
        }
    }

    /**
     * A qty in thousandths: ≥ 0, whole for piece-like units, at most 3 decimals.
     */
    private static function qty(mixed $value, PurchaseOrderItem $poItem, int $no): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (! is_numeric($value) || (float) $value < 0) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.bad_qty', ['line' => $no]));
        }

        if (! Quantity::fitsUnit($value, $poItem->unit)) {
            throw new TransitionNotAllowed(__(Quantity::isWholeUnit($poItem->unit) ? 'goods_receipts.errors.whole_qty' : 'goods_receipts.errors.bad_qty', ['line' => $no, 'unit' => Product::unitLabel($poItem->unit)]));
        }

        return Quantity::milli($value);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{0: GoodsReceiptRejectReason, 1: ?string}
     */
    private static function rejectReason(array $line, int $no): array
    {
        $code = $line['reject_reason_code'] ?? null;
        $code = $code instanceof GoodsReceiptRejectReason ? $code : GoodsReceiptRejectReason::tryFrom((string) $code);

        if ($code === null) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.reject_reason', ['line' => $no]));
        }

        $text = self::text($line['reject_reason_text'] ?? null, 1000);

        if ($code->needsText() && $text === null) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.reject_reason_text', ['line' => $no]));
        }

        return [$code, $text];
    }

    private static function warranty(mixed $value, int $no): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (int) $value != $value || (int) $value < 0 || (int) $value > self::MAX_WARRANTY_MONTHS) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.bad_warranty', ['line' => $no, 'max' => self::MAX_WARRANTY_MONTHS]));
        }

        return (int) $value;
    }

    /**
     * B3 / G20a: date + time, default now, never in the future (a minute's clock skew allowed).
     */
    private static function receivedAt(mixed $value): Carbon
    {
        if ($value === null || $value === '') {
            return now();
        }

        try {
            $at = $value instanceof CarbonInterface ? Carbon::instance($value) : Carbon::parse((string) $value, config('app.timezone'));
        } catch (Throwable) {
            throw TransitionNotAllowed::on('received_at', __('goods_receipts.errors.bad_date'));
        }

        if ($at->gt(now()->addMinute())) {
            throw TransitionNotAllowed::on('received_at', __('goods_receipts.errors.future_date'));
        }

        return $at;
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new TransitionNotAllowed(__('crm.confirm.reason_required'));
        }

        return mb_substr($reason, 0, 1000);
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
