<?php

namespace App\Models;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use App\Services\OneC\DocumentSyncStatus;
use Database\Factories\PurchaseOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An order to a supplier (S12). UZS only for now (user, 2026-11-16, D1): whole sums, exchange_rate/_date null; the
 * currency column stays for the later foreign-currency session.
 *
 * Approval (G9–G13): on submit a PO whose total incl. VAT is strictly above the
 * `purchase_orders.approval_threshold_uzs` setting (empty / missing = every PO) goes to `pending_approval` and needs
 * an admin who is neither its creator nor its submitter (D3; a sole admin may approve their own: self_approved). A PO
 * at or under the threshold is auto-approved: approved_at set, approved_by null. So approved_by = null with
 * approved_at set means "auto-approved under the threshold", not "approver unknown".
 *
 * All writes go through PurchaseOrderWorkflow; who may do what is PurchaseOrderPolicy; who sees money is
 * PurchaseOrderView (D2).
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'warehouse_id', 'expected_at', 'language',
    'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'expected_at_approval', 'self_approved', 'sent_at', 'closed_at', 'closed_by',
    'cancelled_at', 'cancelled_by', 'supplier_ref', 'currency', 'exchange_rate', 'exchange_rate_date', 'subtotal',
    'vat_total', 'total', 'notes', 'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at', 'sync_version',
    'synced_version', 'sync_attempts', 'sync_next_attempt_at',
])]
// S12b G10: the investment tag never leaves the model in arrays / JSON (purchase managers, 1C, Mini App); it is
// written only by InvestmentPool and read only for users with investments.view.
#[Hidden(['investment_agreement_id', 'investment_tagged_by', 'investment_tagged_at'])]
class PurchaseOrder extends Model
{
    /** @use HasFactory<PurchaseOrderFactory> */
    use HasDocumentRelations, HasFactory, HasUlids, SoftDeletes;

    /**
     * Statuses in which the PO is a live order 1C should have (G27): pushed on approval, kept while receiving.
     */
    public const ONE_C_STATUSES = [
        PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received, PurchaseOrderStatus::Closed,
    ];

    /**
     * Statuses whose open qty is "expected" stock (G31).
     */
    public const EXPECTED_STATUSES = [PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expected_at' => 'date',
            'expected_at_approval' => 'date',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'self_approved' => 'boolean',
            'sent_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'investment_tagged_at' => 'datetime',
            'exchange_rate' => 'decimal:6',
            'exchange_rate_date' => 'date',
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'synced_at' => 'datetime',
            'sync_version' => 'integer',
            'synced_version' => 'integer',
            'sync_attempts' => 'integer',
            'sync_next_attempt_at' => 'datetime',
            'status' => PurchaseOrderStatus::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * Waiting for an admin's approval (the admin's badge, G14).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function pendingApproval(Builder $query): void
    {
        $query->where('status', PurchaseOrderStatus::PendingApproval);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function oneCProblem(Builder $query): void
    {
        // One definition with the 1C column, ?sync= and the sync page counts (S16 QA fix).
        DocumentSyncStatus::filter($query, 'problem');
    }

    public function isDraft(): bool
    {
        return $this->status === PurchaseOrderStatus::Draft;
    }

    /**
     * "Own PO" (G11): its creator or the person who submitted it.
     */
    public function isOwnedBy(User $user): bool
    {
        return (int) $this->created_by === $user->id || (int) $this->submitted_by === $user->id;
    }

    /**
     * Approved by an admin on the threshold path (not auto-approved).
     */
    public function isAutoApproved(): bool
    {
        return $this->approved_at !== null && $this->approved_by === null;
    }

    /**
     * The receipts that count (draft or posted; cancelled ones never do).
     *
     * @return HasMany<GoodsReceipt, $this>
     */
    public function activeReceipts(): HasMany
    {
        return $this->goodsReceipts()->where('status', '!=', GoodsReceiptStatus::Cancelled->value);
    }

    /**
     * Queued for 1C but the supplier isn't in 1C yet: "Waiting for the supplier in 1C", never a problem (G27).
     */
    public function awaitsSupplierInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && blank($this->supplier()?->external_1c_id);
    }

    /**
     * The supplier can't be created in 1C from a STIR (foreign, or no STIR): someone must link it to its 1C card by
     * hand (G29); the page shows this hint with "Waiting for the supplier in 1C".
     */
    public function supplierNeedsManualOneCLink(): bool
    {
        $supplier = $this->supplier();

        return $supplier !== null && blank($supplier->external_1c_id) && ($supplier->is_foreign || blank($supplier->tax_id));
    }

    /**
     * A cancelled PO 1C already has: the CRM never sends the cancellation (G28), so staff cancel it in 1C by hand.
     */
    public function needsManualOneCCancel(): bool
    {
        return $this->status === PurchaseOrderStatus::Cancelled && filled($this->external_1c_id);
    }

    /**
     * A closed PO 1C already has: its remaining qty is closed in 1C by hand (G28).
     */
    public function needsManualOneCClose(): bool
    {
        return $this->status === PurchaseOrderStatus::Closed && filled($this->external_1c_id);
    }

    /**
     * The supplier company, archived ones included.
     */
    public function supplier(): ?Company
    {
        if ($this->relationLoaded('company')) {
            return $this->company;
        }

        return $this->company_id === null ? null : Company::withTrashed()->find($this->company_id);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class)->orderBy('line_no');
    }

    /**
     * @return HasMany<GoodsReceipt, $this>
     */
    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    /**
     * The investment agreement whose pool this PO is in (S12b G10). Only for users with investments.view.
     *
     * @return BelongsTo<InvestmentAgreement, $this>
     */
    public function investmentAgreement(): BelongsTo
    {
        return $this->belongsTo(InvestmentAgreement::class);
    }

    /**
     * @return HasMany<SupplierInvoice, $this>
     */
    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }
}
