<?php

namespace App\Models;

use App\Enums\ClientInvoiceStatus;
use App\Enums\ServiceApprovalMethod;
use App\Enums\ServiceBilling;
use App\Enums\ServiceItemKind;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use App\Models\Concerns\HasStaffVisibility;
use Database\Factories\ServiceTicketFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Technical-service job (S14): workshop repair, on-site visit or pre-sale testing. Every status change goes through
 * App\Services\ServiceTickets\ServiceTicketWorkflow. Visibility (Q4): admin, operator, technical service and finance
 * see every ticket (config crm.document_visibility.service-tickets); anyone else with service-tickets.view (sales
 * managers) sees the tickets they manage or opened. Out of scope = 404.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'type', 'equipment_id', 'technician_id',
    'contact_id', 'language', 'source_lead_id', 'source_goods_receipt_id',
    'reported_fault', 'accessories', 'intake_condition', 'diagnosis', 'billing', 'warranty_until_at_intake',
    'billing_at_intake', 'warranty_override_reason', 'overridden_at', 'override_reviewed_at', 'override_reviewed_by',
    'estimate_total', 'estimate_sent_at', 'approved_total', 'estimate_approved_at', 'estimate_approved_by_contact_id',
    'estimate_approved_by_name', 'estimate_approval_method', 'estimate_approved_recorded_by',
    'scheduled_at', 'site_address_id', 'site_address_text',
    'completed_at', 'handed_over_at', 'handed_over_to', 'handed_over_by', 'visit_confirmed_by', 'closed_at', 'cancelled_at',
    'resolution', 'currency', 'subtotal', 'vat_total', 'total', 'notes',
    'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at', 'sync_attempts', 'sync_next_attempt_at',
])]
class ServiceTicket extends Model
{
    /** @use HasFactory<ServiceTicketFactory> */
    use HasDocumentRelations, HasFactory, HasStaffVisibility, HasUlids, SoftDeletes;

    public const VISIBILITY_SECTION = 'service-tickets';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'warranty_until_at_intake' => 'date',
            'overridden_at' => 'datetime',
            'override_reviewed_at' => 'datetime',
            'estimate_total' => 'decimal:2',
            'estimate_sent_at' => 'datetime',
            'approved_total' => 'decimal:2',
            'estimate_approved_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
            'handed_over_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'synced_at' => 'datetime',
            'sync_next_attempt_at' => 'datetime',
            'status' => ServiceTicketStatus::class,
            'type' => ServiceTicketType::class,
            'billing' => ServiceBilling::class,
            'billing_at_intake' => ServiceBilling::class,
            'resolution' => ServiceResolution::class,
            'estimate_approval_method' => ServiceApprovalMethod::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * Open tickets (not closed or cancelled).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), ServiceTicketStatus::open());
    }

    /**
     * Admin "Overrides" filter (R11, C11): a billing override or a paid line made non-billable, not reviewed since.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unreviewedOverride(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('overridden_at'))
            ->where(fn (Builder $query) => $query->whereNull($query->qualifyColumn('override_reviewed_at'))
                ->orWhereColumn($query->qualifyColumn('override_reviewed_at'), '<', $query->qualifyColumn('overridden_at')));
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    public function isPreSale(): bool
    {
        return $this->type === ServiceTicketType::PreSale;
    }

    public function isOnSite(): bool
    {
        return $this->type === ServiceTicketType::OnSite;
    }

    public function isPaid(): bool
    {
        return $this->billing === ServiceBilling::Paid;
    }

    public function hasUnreviewedOverride(): bool
    {
        return $this->overridden_at !== null
            && ($this->override_reviewed_at === null || $this->override_reviewed_at->lt($this->overridden_at));
    }

    /**
     * Σ billable line totals incl. VAT: what the client pays (the estimate, the invoice).
     */
    public function billableTotal(): float
    {
        return (float) $this->items()->where('is_billable', true)->sum('line_total');
    }

    /**
     * Goods lines with qty > 0: the parts that go on the 1C "service parts used" document.
     */
    public function hasPartsLines(): bool
    {
        return $this->items()->where('kind', ServiceItemKind::Part)->where('qty', '>', 0)->exists();
    }

    /**
     * Queued for the 1C parts document while the client has no 1C id yet ("Waiting for the client in 1C", never
     * flagged).
     */
    public function awaitsCompanyInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && $this->company_id !== null && blank($this->company?->external_1c_id);
    }

    /**
     * The ticket's active (draft or issued-or-later) client invoice, if any.
     */
    public function activeInvoice(): ?ClientInvoice
    {
        return $this->clientInvoices()->where('status', '!=', ClientInvoiceStatus::Cancelled)->latest()->first();
    }

    /**
     * @return BelongsTo<Equipment, $this>
     */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contact_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function estimateApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'estimate_approved_by_contact_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvalRecorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'estimate_approved_recorded_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function overrideReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'override_reviewed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function handedOverBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_over_by');
    }

    /**
     * @return BelongsTo<CompanyAddress, $this>
     */
    public function siteAddress(): BelongsTo
    {
        return $this->belongsTo(CompanyAddress::class, 'site_address_id');
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function sourceLead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'source_lead_id');
    }

    /**
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function sourceGoodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'source_goods_receipt_id');
    }

    /**
     * @return HasMany<ServiceTicketItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ServiceTicketItem::class)->orderBy('line_no');
    }

    /**
     * @return HasMany<ClientInvoice, $this>
     */
    public function clientInvoices(): HasMany
    {
        return $this->hasMany(ClientInvoice::class);
    }

    /**
     * The pre-sale hold: one unit of the tested product reserved for the ticket (review §1.3), so it can't be sold
     * untested. Line reservations hang off the lines.
     *
     * @return MorphMany<StockReservation, $this>
     */
    public function reservations(): MorphMany
    {
        return $this->morphMany(StockReservation::class, 'reservable');
    }
}
