<?php

namespace App\Models;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DeliveryMethod;
use App\Enums\DeliveryShortReason;
use App\Enums\DeliveryStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use App\Models\Concerns\HasEDocuments;
use App\Services\OneC\DocumentSyncStatus;
use Database\Factories\DeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Fulfilment of (part of) an accepted order (S10). Statuses go only through App\Services\Documents\DeliveryWorkflow:
 * pending → delivered | partial (some qty not accepted) | cancelled. Completed deliveries are final. Goods lines only
 * (services and SaaS are never shipped). The address is a snapshot taken at creation; address_id stays as a link.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'order_id', 'warehouse_id',
    'assigned_user_id', 'address_id', 'method', 'address_text', 'address_region', 'contact_name', 'contact_phone',
    'courier_instructions', 'planned_at', 'delivered_at', 'completed_by', 'recipient_name', 'power_of_attorney_no',
    'partial_reason_code', 'partial_reason_text', 'carrier_name', 'tracking_no', 'cancelled_at', 'notes',
    'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at', 'sync_attempts', 'sync_next_attempt_at',
])]
class Delivery extends Model
{
    /** @use HasFactory<DeliveryFactory> */
    use HasDocumentRelations, HasEDocuments, HasFactory, HasUlids, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'planned_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'synced_at' => 'datetime',
            'sync_next_attempt_at' => 'datetime',
            'sync_attempts' => 'integer',
            'status' => DeliveryStatus::class,
            'method' => DeliveryMethod::class,
            'partial_reason_code' => DeliveryShortReason::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * Deliveries a user may open (S10 decision 3, F29): deliveries.manage sees all; a courier
     * (deliveries.update-status) only those assigned to them, while pending or completed in the last
     * crm.courier_completed_days days. Everyone else: none.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->can('deliveries.manage')) {
            return;
        }

        if (! $user->can('deliveries.update-status')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $since = now()->subDays((int) config('crm.courier_completed_days', 30));

        $query->where($query->qualifyColumn('assigned_user_id'), $user->id)
            ->where(fn (Builder $query) => $query
                ->where($query->qualifyColumn('status'), DeliveryStatus::Pending)
                ->orWhere(fn (Builder $done) => $done
                    ->whereIn($done->qualifyColumn('status'), [DeliveryStatus::Delivered, DeliveryStatus::Partial])
                    ->where($done->qualifyColumn('delivered_at'), '>=', $since))
                ->orWhere(fn (Builder $cancelled) => $cancelled
                    ->where($cancelled->qualifyColumn('status'), DeliveryStatus::Cancelled)
                    ->where($cancelled->qualifyColumn('cancelled_at'), '>=', $since)));
    }

    /**
     * The same rule as visibleTo() for one delivery. A courier sees a cancelled one (badge) but never its reason.
     */
    public function isVisibleTo(User $user): bool
    {
        if ($user->can('deliveries.manage')) {
            return true;
        }

        if (! $user->can('deliveries.update-status') || $this->assigned_user_id !== $user->id) {
            return false;
        }

        $since = now()->subDays((int) config('crm.courier_completed_days', 30));

        return match (true) {
            $this->status === DeliveryStatus::Pending => true,
            $this->isCompleted() => (bool) $this->delivered_at?->gte($since),
            $this->status === DeliveryStatus::Cancelled => (bool) $this->cancelled_at?->gte($since),
            default => false,
        };
    }

    /**
     * Completed deliveries (delivered or partial): final, they count towards the order's accepted quantities.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function completed(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), [DeliveryStatus::Delivered, DeliveryStatus::Partial]);
    }

    /**
     * Shipments whose 1C push keeps failing ("1C problem", from the first failure).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function oneCProblem(Builder $query): void
    {
        // One definition with the 1C column, ?sync= and the sync page counts (S16 QA fix).
        DocumentSyncStatus::filter($query, 'problem');
    }

    public function isCompleted(): bool
    {
        return in_array($this->status, [DeliveryStatus::Delivered, DeliveryStatus::Partial], true);
    }

    /**
     * Queued for 1C but its order isn't in 1C yet: shown as "Waiting for the order in 1C", never as a problem.
     */
    public function awaitsOrderInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && blank($this->order?->external_1c_id);
    }

    /**
     * A courier assigned who can no longer open deliveries (role removed): "Courier has no access" (F21).
     */
    public function courierLacksAccess(): bool
    {
        return $this->assigned_user_id !== null && ($this->courier === null || ! $this->courier->can('deliveries.update-status'));
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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
    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /**
     * @return BelongsTo<CompanyAddress, $this>
     */
    public function address(): BelongsTo
    {
        return $this->belongsTo(CompanyAddress::class, 'address_id');
    }

    /**
     * Invoices that billed this delivery (S11): at most one is not cancelled (active_delivery_id unique).
     *
     * @return HasMany<ClientInvoice, $this>
     */
    public function clientInvoices(): HasMany
    {
        return $this->hasMany(ClientInvoice::class);
    }

    /**
     * The delivery's draft or issued-or-later invoice, if any.
     *
     * @return HasOne<ClientInvoice, $this>
     */
    public function activeInvoice(): HasOne
    {
        return $this->hasOne(ClientInvoice::class)->where('status', '!=', ClientInvoiceStatus::Cancelled);
    }

    /**
     * Completed with something accepted: billable once (accepted 0 = nothing to bill, S11).
     */
    public function hasAcceptedGoods(): bool
    {
        return $this->isCompleted() && $this->items->contains(fn (DeliveryItem $item): bool => (float) $item->qty_accepted > 0);
    }

    /**
     * @return HasMany<DeliveryItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(DeliveryItem::class)->orderBy('line_no');
    }
}
