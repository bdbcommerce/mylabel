<?php

namespace App\Services\Documents;

use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\GoodsReceiptStatus;
use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RegistrationStatus;
use App\Jobs\NotifyAdminsOfPurchaseOrderApproval;
use App\Jobs\NotifyPurchaseOrderDecision;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Policies\PurchaseOrderPolicy;
use App\Services\OneC\PurchaseOrderSync;
use App\Services\Pricing\StockAvailability;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The only writer of purchase_orders.status (S12 review §2.1, G1–G14, G27–G28; user 2026-11-16 D1–D3, G10, G28):
 *
 *   draft → pending_approval | approved (submit: the UZS total incl. VAT strictly above the threshold, or no threshold
 *   set, needs an admin; otherwise auto-approved), pending_approval → approved (approve) | draft (return with a
 *   comment / withdraw), approved → sent (mark sent), approved / sent → draft (reopen while no receipt exists),
 *   partially_received → closed (close remaining), draft / pending_approval / approved / sent → cancelled (reason).
 *   partially_received / received are derived from posted goods receipts (part B).
 *
 * The number is taken at creation (internal, gaps accepted). Lines only in draft: goods with a 1C id, not archived,
 * not services (G4); one line per product (G8); qty whole for piece-like units (G5); price whole UZS incl. VAT,
 * prefilled from the last PO of the same product and supplier (G6), required > 0 at submit; VAT the product's (0 for
 * a foreign supplier) unless typed. UZS only (D1). Supplier: is_supplier, approved, not archived; a blocked one gets
 * no new PO, submit or approve (G3). Every method authorises through PurchaseOrderPolicy on the locked row, runs in
 * one transaction, re-checks the status inside the lock and writes its history through StatusRecorder. Approval
 * queues the PO for 1C (PurchaseOrderSync); cancel / close are never sent (G28).
 */
class PurchaseOrderWorkflow
{
    public const THRESHOLD_SETTING = 'purchase_orders.approval_threshold_uzs';

    /** Largest qty / unit price accepted on a line (fits decimal(12,3) / decimal(15,2) with room for totals). */
    private const MAX_QTY = 999_999_999;

    private const MAX_PRICE = 9_999_999_999;

    private const MAX_LINE_TOTAL = 9_999_999_999_999;

    public function __construct(
        private StatusRecorder $history,
        private PurchaseOrderSync $oneC,
        private StockAvailability $stock,
    ) {}

    /**
     * The approval threshold in whole UZS, or null when it is not set (then every PO needs approval, G9).
     */
    public static function threshold(): ?int
    {
        $value = Setting::lookup(self::THRESHOLD_SETTING);

        return is_numeric($value) && (float) $value >= 0 ? (int) round((float) $value) : null;
    }

    /**
     * G9/G10: the UZS total incl. VAT strictly above the threshold (equal = auto); no threshold = always.
     */
    public static function needsApproval(float|int|string $total): bool
    {
        $threshold = self::threshold();

        return $threshold === null || DocumentTotals::wholeSum($total) > $threshold;
    }

    /**
     * A new draft with no lines (or the given ones): the number now, the default warehouse (G20), language ru for a
     * foreign supplier else uz unless given (G35).
     *
     * @param  array{company_id: int, expected_at?: CarbonInterface|string|null, supplier_ref?: ?string, notes?: ?string, language?: ?string, currency?: ?string}  $header
     * @param  list<array{product_id: int, qty: float|int|string, unit_price?: float|int|string|null, vat_rate?: float|int|string|null}>  $lines
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function create(User $actor, array $header, array $lines = []): PurchaseOrder
    {
        Gate::forUser($actor)->authorize('create', PurchaseOrder::class);
        self::currency($header['currency'] ?? null);

        return DB::transaction(function () use ($actor, $header, $lines): PurchaseOrder {
            $supplier = $this->eligibleSupplier((int) ($header['company_id'] ?? 0));

            $purchaseOrder = PurchaseOrder::create([
                'number' => DocumentSequence::next('purchase_order'),
                'status' => PurchaseOrderStatus::Draft,
                'company_id' => $supplier->id,
                'manager_id' => $actor->id,
                'created_by' => $actor->id,
                'warehouse_id' => $this->stock->defaultWarehouseId(),
                'expected_at' => self::date($header['expected_at'] ?? null),
                'language' => self::language($header['language'] ?? null, $supplier),
                'supplier_ref' => self::text($header['supplier_ref'] ?? null, 64),
                'notes' => self::text($header['notes'] ?? null, 5000),
                'currency' => 'UZS',
                'exchange_rate' => null,
                'exchange_rate_date' => null,
            ]);

            if ($lines !== []) {
                $this->writeLines($purchaseOrder, $this->buildLines($purchaseOrder, $supplier, $lines, collect()));
            }

            $this->history->record($purchaseOrder, null, PurchaseOrderStatus::Draft, $actor, null, null, ['lines' => count($lines)]);

            return $purchaseOrder->load('items');
        });
    }

    /**
     * Save a PO. Header fields (expected date, supplier ref, note, language) until cancelled, never re-approved and
     * never re-sent to 1C (G7); the supplier (company_id) and the lines ($lines not null) only in draft. Only the keys
     * given change. Changed lines of a PO that was submitted before get a lines_changed history row.
     *
     * @param  array{company_id?: int, expected_at?: CarbonInterface|string|null, supplier_ref?: ?string, notes?: ?string, language?: ?string, currency?: ?string}  $header
     * @param  list<array{product_id: int, qty: float|int|string, unit_price?: float|int|string|null, vat_rate?: float|int|string|null}>|null  $lines
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function update(PurchaseOrder $purchaseOrder, User $actor, array $header, ?array $lines = null): PurchaseOrder
    {
        if (array_key_exists('currency', $header)) {
            self::currency($header['currency']);
        }

        return DB::transaction(function () use ($purchaseOrder, $actor, $header, $lines): PurchaseOrder {
            $draftOnly = $lines !== null || array_key_exists('company_id', $header);
            $locked = $this->lock($purchaseOrder, $draftOnly ? [PurchaseOrderStatus::Draft] : null);

            if ($locked->status === PurchaseOrderStatus::Cancelled) {
                throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
            }

            Gate::forUser($actor)->authorize($draftOnly ? 'updateLines' : 'update', $locked);

            $supplier = array_key_exists('company_id', $header) && (int) $header['company_id'] !== (int) $locked->company_id
                ? $this->eligibleSupplier((int) $header['company_id'])
                : Company::withTrashed()->findOrFail($locked->company_id);

            $locked->fill([
                'company_id' => $supplier->id,
                ...(array_key_exists('expected_at', $header) ? ['expected_at' => self::date($header['expected_at'])] : []),
                ...(array_key_exists('supplier_ref', $header) ? ['supplier_ref' => self::text($header['supplier_ref'], 64)] : []),
                ...(array_key_exists('notes', $header) ? ['notes' => self::text($header['notes'], 5000)] : []),
                ...(array_key_exists('language', $header) ? ['language' => self::language($header['language'], $supplier)] : []),
            ]);

            foreach (['company_id', 'expected_at', 'supplier_ref', 'language'] as $field) {
                if (! $locked->isDraft() && $locked->isDirty($field)) {
                    $this->history->event($locked, $locked->status, DocumentHistoryEvent::FieldChanged, $actor, null, null,
                        ['field' => $field, 'old' => self::plain($locked->getOriginal($field)), 'new' => self::plain($locked->getAttribute($field))]);
                }
            }

            $locked->save();

            if ($lines !== null) {
                $existing = $this->lockItems($locked);
                $built = $this->buildLines($locked, $supplier, $lines, $existing);
                $before = self::snapshot($existing->all());
                $after = self::snapshot($built);

                if ($before !== $after) {
                    $locked->items()->delete();
                    $this->writeLines($locked, $built);

                    if ($locked->submitted_at !== null) {
                        $this->history->event($locked, PurchaseOrderStatus::Draft, DocumentHistoryEvent::LinesChanged, $actor, null, null, ['old' => $before, 'new' => $after]);
                    }
                }
            }

            $locked->touch();

            return $locked->load('items');
        });
    }

    /**
     * Add a product to a draft (G8): already on the PO → that line's qty + 1; else a new line of 1 with the last
     * price from this supplier (or none yet) and the default VAT. Returns whether it merged into an existing line.
     *
     * @return array{purchase_order: PurchaseOrder, merged: bool, line_no: int}
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function addProduct(PurchaseOrder $purchaseOrder, User $actor, int $productId): array
    {
        return DB::transaction(function () use ($purchaseOrder, $actor, $productId): array {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::Draft]);
            Gate::forUser($actor)->authorize('updateLines', $locked);
            $supplier = Company::withTrashed()->findOrFail($locked->company_id);
            $items = $this->lockItems($locked);
            $line = $items->firstWhere('product_id', $productId);

            if ($line !== null) {
                $qty = Quantity::fromMilli(Quantity::milli($line->qty) + 1000);
                $line->update(['qty' => $qty, ...DocumentTotals::line($qty, $line->unit_price, 0, $line->vat_rate)]);
            } else {
                $product = $this->eligibleProduct($productId);
                $price = $this->lastPrice($supplier->id, $product->id, $locked->id) ?? 0;
                $vat = self::defaultVat($product, $supplier);
                $line = $locked->items()->create([
                    'line_no' => ((int) $items->max('line_no')) + 1,
                    ...self::snapshotOf($product),
                    'qty' => 1,
                    'unit_price' => $price,
                    'discount_pct' => 0,
                    'vat_rate' => $vat,
                    ...DocumentTotals::line(1, $price, 0, $vat),
                ]);
            }

            $this->refreshTotals($locked);

            return ['purchase_order' => $locked->load('items'), 'merged' => $items->contains('id', $line->id), 'line_no' => (int) $line->line_no];
        });
    }

    /**
     * Soft-delete a draft that was never submitted (its creator or an admin); the number gap is accepted.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function delete(PurchaseOrder $purchaseOrder, User $actor): void
    {
        DB::transaction(function () use ($purchaseOrder, $actor): void {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::Draft]);

            if ($locked->submitted_at !== null) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.delete_submitted'));
            }

            Gate::forUser($actor)->authorize('delete', $locked);
            $this->history->event($locked, PurchaseOrderStatus::Draft, DocumentHistoryEvent::Deleted, $actor);
            $locked->delete();
        });
    }

    /**
     * draft → approved (at or under the threshold: auto-approved, approved_by null) or pending_approval (above it, or
     * no threshold; admins with Telegram are told). Needs ≥ 1 line, every price > 0, an eligible supplier.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function submit(PurchaseOrder $purchaseOrder, User $actor): PurchaseOrder
    {
        $submitted = DB::transaction(function () use ($purchaseOrder, $actor): PurchaseOrder {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::Draft]);
            Gate::forUser($actor)->authorize('submit', $locked);
            $this->eligibleSupplier((int) $locked->company_id);
            self::currency($locked->currency);
            $items = $this->lockItems($locked);

            if ($items->isEmpty()) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.no_lines'));
            }

            foreach ($items as $item) {
                if ((float) $item->unit_price <= 0) {
                    throw TransitionNotAllowed::on('line:'.($item->line_no - 1).':unit_price', __('purchase_orders.errors.price_required', ['line' => $item->line_no]));
                }

                if ($item->product_id === null || Product::query()->whereKey($item->product_id)->whereNotNull('external_1c_id')->doesntExist()) {
                    throw new TransitionNotAllowed(__('purchase_orders.errors.product_gone', ['line' => $item->line_no, 'name' => $item->name]));
                }
            }

            $this->refreshTotals($locked);
            $threshold = self::threshold();
            $pending = self::needsApproval($locked->total);
            $meta = ['total' => (float) $locked->total, 'threshold' => $threshold];

            $locked->fill([
                'status' => $pending ? PurchaseOrderStatus::PendingApproval : PurchaseOrderStatus::Approved,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'approved_by' => null,
                'approved_at' => $pending ? null : now(),
                // S15a-2 P2: the expected date at approval (auto-approval here).
                'expected_at_approval' => $pending ? null : $locked->expected_at,
                'self_approved' => false,
            ])->save();

            $this->history->record($locked, PurchaseOrderStatus::Draft, $locked->status, $actor, null, null, $meta,
                $pending ? DocumentHistoryEvent::SubmittedForApproval : DocumentHistoryEvent::AutoApproved);

            if (! $pending) {
                $this->oneC->markApproved($locked);
            }

            return $locked;
        });

        if ($submitted->status === PurchaseOrderStatus::PendingApproval) {
            NotifyAdminsOfPurchaseOrderApproval::dispatch($submitted->id);
        }

        return $submitted;
    }

    /**
     * pending_approval → approved by an admin who is neither the creator nor the submitter, unless the only admin
     * (then self_approved, logged and flagged, D3). The supplier must still be eligible (G3). Queued for 1C; the
     * submitter is told.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function approve(PurchaseOrder $purchaseOrder, User $actor): PurchaseOrder
    {
        $approved = DB::transaction(function () use ($purchaseOrder, $actor): PurchaseOrder {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::PendingApproval]);
            $response = Gate::forUser($actor)->inspect('approve', $locked);

            if ($response->denied() && Gate::forUser($actor)->allows('decide', $locked)) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.own_po'));
            }

            $response->authorize();
            $this->eligibleSupplier((int) $locked->company_id);
            $self = $locked->isOwnedBy($actor);

            $locked->fill([
                'status' => PurchaseOrderStatus::Approved,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'expected_at_approval' => $locked->expected_at,
                'self_approved' => $self,
            ])->save();

            $this->history->record($locked, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Approved, $actor, null, null,
                ['total' => (float) $locked->total, 'self_approved' => $self ?: null],
                $self ? DocumentHistoryEvent::SelfApproved : DocumentHistoryEvent::Approved);

            $this->oneC->markApproved($locked);

            return $locked;
        });

        $this->notifySubmitter($approved, $actor, 'approved');

        return $approved;
    }

    /**
     * pending_approval → draft by an admin, with a required comment (replaces a "rejected" status). The submitter is
     * told.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function returnToDraft(PurchaseOrder $purchaseOrder, User $actor, string $comment): PurchaseOrder
    {
        $comment = self::reason($comment);

        $returned = DB::transaction(function () use ($purchaseOrder, $actor, $comment): PurchaseOrder {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::PendingApproval]);
            Gate::forUser($actor)->authorize('returnToDraft', $locked);

            $locked->update(['status' => PurchaseOrderStatus::Draft]);
            $this->history->record($locked, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Draft, $actor, $comment, null, null, DocumentHistoryEvent::Returned);

            return $locked;
        });

        $this->notifySubmitter($returned, $actor, 'returned', $comment);

        return $returned;
    }

    /**
     * pending_approval → draft by its creator or submitter, to change it before an admin acts.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function withdraw(PurchaseOrder $purchaseOrder, User $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($purchaseOrder, $actor): PurchaseOrder {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::PendingApproval]);
            Gate::forUser($actor)->authorize('withdraw', $locked);

            $locked->update(['status' => PurchaseOrderStatus::Draft]);
            $this->history->record($locked, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Draft, $actor, null, null, null, DocumentHistoryEvent::Withdrawn);

            return $locked;
        });
    }

    /**
     * approved → sent: marked by hand once the PO went to the supplier (it then shows in the supplier's Mini App).
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function markSent(PurchaseOrder $purchaseOrder, User $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($purchaseOrder, $actor): PurchaseOrder {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::Approved]);
            Gate::forUser($actor)->authorize('markSent', $locked);

            $locked->update(['status' => PurchaseOrderStatus::Sent, 'sent_at' => now()]);
            $this->history->record($locked, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent, $actor);

            return $locked;
        });
    }

    /**
     * approved / sent → draft for changes (reason required), only while no goods receipt exists (draft or posted).
     * The approval is cleared; it must be submitted again (threshold re-applied). A version not yet sent to 1C is
     * dropped; if 1C has the PO, the next approval sends the whole document again (G27).
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function reopen(PurchaseOrder $purchaseOrder, User $actor, string $reason): PurchaseOrder
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($purchaseOrder, $actor, $reason): PurchaseOrder {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent]);
            Gate::forUser($actor)->authorize('reopen', $locked);

            if ($this->receipts($locked)->exists()) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.has_receipts'));
            }

            $this->refuseIfInvoiced($locked);

            $from = $locked->status;
            $locked->fill([
                'status' => PurchaseOrderStatus::Draft,
                'approved_by' => null,
                'approved_at' => null,
                // Set again by the re-approval (S15a-2 P2).
                'expected_at_approval' => null,
                'self_approved' => false,
            ]);
            $this->oneC->forget($locked);
            $locked->save();

            $this->history->record($locked, $from, PurchaseOrderStatus::Draft, $actor, $reason, null,
                ['in_1c' => filled($locked->external_1c_id) ?: null], DocumentHistoryEvent::Reopened);

            return $locked;
        });
    }

    /**
     * partially_received → closed (short-close, reason required): the open qty will never come. Needs ≥ 1 posted
     * receipt and no draft receipt. Not sent to 1C (G28): needsManualOneCClose() reminds staff.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function closeRemaining(PurchaseOrder $purchaseOrder, User $actor, string $reason): PurchaseOrder
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($purchaseOrder, $actor, $reason): PurchaseOrder {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::PartiallyReceived]);
            Gate::forUser($actor)->authorize('closeRemaining', $locked);

            if ($this->receipts($locked, GoodsReceiptStatus::Draft)->exists()) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.draft_receipt'));
            }

            if ($this->receipts($locked, GoodsReceiptStatus::Posted)->doesntExist()) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.nothing_received'));
            }

            $locked->update(['status' => PurchaseOrderStatus::Closed, 'closed_at' => now(), 'closed_by' => $actor->id]);
            $this->history->record($locked, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Closed, $actor, $reason, null,
                ['open' => $this->openLines($locked)]);
            // S13 U1: nothing more will come, so a prepaid invoice still short is flagged now.
            app(SupplierInvoiceWorkflow::class)->recheckPrepaid($locked);

            return $locked;
        });
    }

    /**
     * draft / pending_approval / approved / sent → cancelled (reason required). Refused once any receipt exists
     * (posted: use Close remaining; draft: cancel it first). Never sent to 1C (G28): a PO 1C has shows the "cancel it
     * in 1C by hand" reminder (needsManualOneCCancel()); one 1C never got simply stops waiting.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function cancel(PurchaseOrder $purchaseOrder, User $actor, string $reason): PurchaseOrder
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($purchaseOrder, $actor, $reason): PurchaseOrder {
            $locked = $this->lock($purchaseOrder, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent]);
            Gate::forUser($actor)->authorize('cancel', $locked);

            if ($this->receipts($locked, GoodsReceiptStatus::Posted)->exists()) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.cancel_received'));
            }

            if ($this->receipts($locked, GoodsReceiptStatus::Draft)->exists()) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.draft_receipt'));
            }

            $this->refuseIfInvoiced($locked);

            $from = $locked->status;
            $locked->fill(['status' => PurchaseOrderStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $actor->id]);
            $this->oneC->forget($locked);
            $locked->save();

            $this->history->record($locked, $from, PurchaseOrderStatus::Cancelled, $actor, $reason, null, array_filter([
                'was_sent' => $locked->sent_at !== null ?: null,
                'in_1c' => filled($locked->external_1c_id) ?: null,
            ]) ?: null);

            return $locked;
        });
    }

    /**
     * S13: a PO billed on a confirmed supplier invoice (e.g. a prepayment before any receipt) can't be reopened or
     * cancelled, so its lines never drift under the invoice; reject or reopen the invoice first.
     */
    private function refuseIfInvoiced(PurchaseOrder $purchaseOrder): void
    {
        $number = SupplierInvoice::query()->committed()
            ->whereHas('items.purchaseOrderItem', fn ($query) => $query->where('purchase_order_id', $purchaseOrder->id))
            ->value('number');

        if ($number !== null) {
            throw new TransitionNotAllowed(__('supplier_invoices.errors.po_invoiced', ['number' => $number]));
        }
    }

    /**
     * G6 prefill: the unit price of this product on this supplier's latest UZS PO that wasn't cancelled (this PO left
     * out), or null. Money: callers show it only to PurchaseOrderPolicy::viewMoney users.
     */
    public function lastPrice(int $companyId, int $productId, ?string $exceptPurchaseOrderId = null): ?float
    {
        $price = PurchaseOrderItem::query()
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_order_items.product_id', $productId)
            ->where('purchase_orders.company_id', $companyId)
            ->where('purchase_orders.currency', 'UZS')
            ->where('purchase_orders.status', '!=', PurchaseOrderStatus::Cancelled->value)
            ->whereNull('purchase_orders.deleted_at')
            ->where('purchase_order_items.unit_price', '>', 0)
            ->when($exceptPurchaseOrderId !== null, fn ($query) => $query->where('purchase_orders.id', '!=', $exceptPurchaseOrderId))
            ->orderByDesc('purchase_orders.created_at')
            ->orderByDesc('purchase_order_items.id')
            ->value('purchase_order_items.unit_price');

        return $price === null ? null : (float) $price;
    }

    /**
     * Admins' badge (G14): POs waiting for approval; 0 for anyone who can't approve.
     */
    public static function pendingApprovalCount(User $user): int
    {
        return $user->can('purchase-orders.approve') ? PurchaseOrder::query()->pendingApproval()->count() : 0;
    }

    /**
     * @param  list<PurchaseOrderStatus>|null  $expected
     */
    private function lock(PurchaseOrder $purchaseOrder, ?array $expected): PurchaseOrder
    {
        $locked = PurchaseOrder::query()->whereKey($purchaseOrder->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.gone'));
        }

        if ($expected !== null && ! in_array($locked->status, $expected, true)) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
        }

        return $locked;
    }

    /**
     * @return Collection<int, PurchaseOrderItem>
     */
    private function lockItems(PurchaseOrder $purchaseOrder): Collection
    {
        return PurchaseOrderItem::query()->where('purchase_order_id', $purchaseOrder->id)->orderBy('id')->lockForUpdate()->get()->sortBy('line_no')->values();
    }

    /**
     * Receipts of the PO that count: draft and posted (cancelled ones never do), or only $status.
     *
     * @return Builder<GoodsReceipt>
     */
    private function receipts(PurchaseOrder $purchaseOrder, ?GoodsReceiptStatus $status = null): Builder
    {
        return GoodsReceipt::query()->where('purchase_order_id', $purchaseOrder->id)
            ->when($status !== null,
                fn ($query) => $query->where('status', $status->value),
                fn ($query) => $query->where('status', '!=', GoodsReceiptStatus::Cancelled->value));
    }

    /**
     * Lines still open when the PO is closed (for the history row).
     *
     * @return list<array{line_no: int, open: float}>
     */
    private function openLines(PurchaseOrder $purchaseOrder): array
    {
        $received = app(PurchaseOrderExpectations::class)->receivedQuantities([$purchaseOrder->id]);

        return $purchaseOrder->items()->get()
            ->map(fn (PurchaseOrderItem $item): array => ['line_no' => (int) $item->line_no, 'open' => Quantity::fromMilli(max(0, Quantity::milli($item->qty) - ($received[$item->id] ?? 0)))])
            ->filter(fn (array $line): bool => $line['open'] > 0)
            ->values()->all();
    }

    /**
     * G3: an approved, non-archived supplier that isn't blocked.
     */
    private function eligibleSupplier(int $companyId): Company
    {
        $company = Company::withTrashed()->find($companyId);

        if ($company === null || ! $company->is_supplier) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.not_supplier'));
        }

        if ($company->trashed()) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.supplier_archived'));
        }

        if ($company->registration_status !== RegistrationStatus::Approved) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.supplier_pending'));
        }

        if ($company->status === CompanyStatus::Blocked) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.supplier_blocked'));
        }

        return $company;
    }

    /**
     * G4: goods only (not a service), known to 1C, not archived or deleted.
     */
    private function eligibleProduct(int $productId): Product
    {
        $product = Product::query()->find($productId);

        if ($product === null || $product->status === ProductStatus::Archived) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.product_unavailable'));
        }

        if ($product->kind === ProductKind::Service) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.product_service', ['name' => $product->name]));
        }

        if (blank($product->external_1c_id)) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.product_not_in_1c', ['name' => $product->name]));
        }

        return $product;
    }

    /**
     * The validated lines, numbered 1..n in the given order. A product already on the PO stays allowed even if it was
     * archived meanwhile; a new one must be eligible.
     *
     * @param  list<array<string, mixed>>  $input
     * @param  Collection<int, PurchaseOrderItem>  $existing
     * @return list<array<string, mixed>>
     */
    private function buildLines(PurchaseOrder $purchaseOrder, Company $supplier, array $input, Collection $existing): array
    {
        $lines = [];
        $seen = [];

        foreach (array_values($input) as $index => $line) {
            $lineNo = $index + 1;
            $productId = (int) ($line['product_id'] ?? 0);
            $current = $existing->firstWhere('product_id', $productId);
            $product = $current !== null ? Product::withTrashed()->find($productId) : $this->eligibleProduct($productId);

            if ($product === null || $product->trashed()) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.product_gone', ['line' => $lineNo, 'name' => $current?->name ?? '—']));
            }

            if (isset($seen[$productId])) {
                throw new TransitionNotAllowed(__('purchase_orders.errors.line_twice', ['name' => $product->name]));
            }

            $seen[$productId] = true;
            $qty = $line['qty'] ?? null;

            if (! is_numeric($qty) || (float) $qty <= 0 || (float) $qty > self::MAX_QTY) {
                throw TransitionNotAllowed::on('line:'.($lineNo - 1).':qty', __('purchase_orders.errors.bad_qty', ['line' => $lineNo]));
            }

            $unit = $current?->unit ?? $product->unit;

            if (! Quantity::fitsUnit($qty, $unit)) {
                throw TransitionNotAllowed::on('line:'.($lineNo - 1).':qty', __(Quantity::isWholeUnit($unit) ? 'purchase_orders.errors.whole_qty' : 'purchase_orders.errors.bad_qty', ['line' => $lineNo, 'unit' => Product::unitLabel($unit)]));
            }

            $price = self::price($line['unit_price'] ?? null, $lineNo)
                ?? ($current !== null && (float) $current->unit_price > 0 ? (float) $current->unit_price : null)
                ?? $this->lastPrice($supplier->id, $product->id, $purchaseOrder->id)
                ?? 0.0;
            $vat = self::vat($line['vat_rate'] ?? null, $lineNo) ?? ($current !== null ? (float) $current->vat_rate : self::defaultVat($product, $supplier));
            $qty = Quantity::fromMilli(Quantity::milli($qty));

            if ($price * $qty > self::MAX_LINE_TOTAL) {
                throw TransitionNotAllowed::on('line:'.($lineNo - 1).':unit_price', __('purchase_orders.errors.line_too_large', ['line' => $lineNo]));
            }

            $lines[] = [
                'line_no' => $lineNo,
                ...($current !== null ? ['product_id' => $product->id, 'sku' => $current->sku, 'name' => $current->name, 'unit' => $current->unit] : self::snapshotOf($product)),
                'qty' => $qty,
                'unit_price' => $price,
                'discount_pct' => 0,
                'vat_rate' => $vat,
                ...DocumentTotals::line($qty, $price, 0, $vat),
            ];
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function writeLines(PurchaseOrder $purchaseOrder, array $lines): void
    {
        foreach ($lines as $line) {
            $purchaseOrder->items()->create($line);
        }

        $this->refreshTotals($purchaseOrder);
    }

    private function refreshTotals(PurchaseOrder $purchaseOrder): void
    {
        $purchaseOrder->update(DocumentTotals::header($purchaseOrder->items()->get()));
    }

    /**
     * @return array{product_id: int, sku: ?string, name: string, unit: string}
     */
    private static function snapshotOf(Product $product): array
    {
        return ['product_id' => $product->id, 'sku' => $product->sku, 'name' => $product->name, 'unit' => $product->unit ?: 'pcs'];
    }

    /**
     * @param  list<PurchaseOrderItem|array<string, mixed>>  $lines
     * @return list<array{line_no: int, product_id: ?int, qty: float, unit_price: float, vat_rate: float}>
     */
    private static function snapshot(array $lines): array
    {
        return array_map(fn (PurchaseOrderItem|array $line): array => [
            'line_no' => (int) data_get($line, 'line_no'),
            'product_id' => data_get($line, 'product_id') === null ? null : (int) data_get($line, 'product_id'),
            'qty' => round((float) data_get($line, 'qty'), 3),
            'unit_price' => round((float) data_get($line, 'unit_price'), 2),
            'vat_rate' => round((float) data_get($line, 'vat_rate'), 2),
        ], array_values($lines));
    }

    /**
     * G6: the product's VAT, 0 for a foreign supplier (import VAT is paid at customs).
     */
    private static function defaultVat(Product $product, Company $supplier): float
    {
        return $supplier->is_foreign ? 0.0 : (float) ($product->vat_rate ?? 12);
    }

    /**
     * D1: whole UZS > 0; null / empty = not given (prefill). 0 is kept as "not entered yet" (refused at submit).
     */
    private static function price(mixed $value, int $lineNo): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > self::MAX_PRICE) {
            throw TransitionNotAllowed::on('line:'.($lineNo - 1).':unit_price', __('purchase_orders.errors.bad_price', ['line' => $lineNo]));
        }

        if (abs((float) $value - round((float) $value)) > 1e-9) {
            throw TransitionNotAllowed::on('line:'.($lineNo - 1).':unit_price', __('purchase_orders.errors.whole_price', ['line' => $lineNo]));
        }

        return (float) round((float) $value);
    }

    private static function vat(mixed $value, int $lineNo): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100 || abs((float) $value * 100 - round((float) $value * 100)) > 1e-6) {
            throw TransitionNotAllowed::on('line:'.($lineNo - 1).':vat_rate', __('purchase_orders.errors.bad_vat', ['line' => $lineNo]));
        }

        return round((float) $value, 2);
    }

    /**
     * D1: UZS only; an empty currency means UZS.
     */
    private static function currency(mixed $currency): void
    {
        if ($currency !== null && $currency !== '' && ! in_array(strtoupper((string) $currency), (array) config('crm.purchase_orders.currencies', ['UZS']), true)) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.currency'));
        }
    }

    private static function language(mixed $language, Company $supplier): string
    {
        $language = is_string($language) ? strtolower(trim($language)) : null;

        if ($language !== null && $language !== '') {
            return in_array($language, (array) config('crm.locales'), true) ? $language : throw new TransitionNotAllowed(__('purchase_orders.errors.language'));
        }

        return $supplier->is_foreign ? 'ru' : 'uz';
    }

    private static function date(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return ($value instanceof CarbonInterface ? Carbon::instance($value) : Carbon::parse((string) $value, config('app.timezone')))->startOfDay();
        } catch (Throwable) {
            throw TransitionNotAllowed::on('expected_at', __('purchase_orders.errors.bad_date'));
        }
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

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof CarbonInterface => $value->format('Y-m-d'),
            $value instanceof BackedEnum => $value->value,
            default => $value,
        };
    }

    /**
     * Tell the submitter about an admin's decision (G14), unless they decided it themselves.
     */
    private function notifySubmitter(PurchaseOrder $purchaseOrder, User $actor, string $decision, ?string $comment = null): void
    {
        if ($purchaseOrder->submitted_by === null || (int) $purchaseOrder->submitted_by === $actor->id) {
            return;
        }

        NotifyPurchaseOrderDecision::dispatch($purchaseOrder->id, $decision, $comment);
    }

    /**
     * Whether $user would self-approve this PO (the only admin and its creator / submitter): the confirm text says so.
     */
    public static function isSelfApproval(PurchaseOrder $purchaseOrder, User $user): bool
    {
        return $purchaseOrder->isOwnedBy($user) && PurchaseOrderPolicy::isSoleAdmin($user);
    }
}
