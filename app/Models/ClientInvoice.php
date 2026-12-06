<?php

namespace App\Models;

use App\Enums\ClientInvoiceStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use App\Models\Concerns\HasEDocuments;
use App\Services\Documents\InvoiceBilling;
use App\Services\OneC\DocumentSyncStatus;
use App\Services\Search\SearchTerm;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Factories\ClientInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Bill we issue to a client (S11): for one completed delivery (its accepted qty at the order's prices, plus ticked
 * service lines), for a completed service-only order, for an order's remaining services, or (S14) a paid service
 * ticket. Statuses go only through App\Services\Documents\InvoiceWorkflow: draft → issued (number taken now) →
 * partially_paid / paid (derived from active allocations of confirmed payments, Part B) or → cancelled. A draft is
 * deleted (soft) instead of cancelled. "Overdue" is a filter, not a status.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'order_id', 'delivery_id', 'service_ticket_id',
    'sales_contract_id', 'language', 'payment_terms_days', 'payment_terms_basis', 'bank_details', 'issued_at',
    'issued_by', 'due_date', 'due_date_manual', 'currency', 'subtotal', 'vat_total', 'total', 'paid_total', 'notes',
    'cancelled_at', 'cancelled_by', 'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at', 'sync_attempts',
    'sync_next_attempt_at',
])]
class ClientInvoice extends Model
{
    /** @use HasFactory<ClientInvoiceFactory> */
    use HasDocumentRelations, HasEDocuments, HasFactory, HasUlids, SoftDeletes;

    /**
     * Statuses that count as billed (the delivery / service lines are taken) and are open for payment.
     */
    public const OPEN_STATUSES = [ClientInvoiceStatus::Issued, ClientInvoiceStatus::PartiallyPaid];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'due_date' => 'date',
            'due_date_manual' => 'boolean',
            'payment_terms_days' => 'integer',
            'bank_details' => 'array',
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_total' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'synced_at' => 'datetime',
            'sync_next_attempt_at' => 'datetime',
            'sync_attempts' => 'integer',
            'status' => ClientInvoiceStatus::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * due_date is a calendar date: always stored as Y-m-d, never with a time (QA m4), whatever is assigned.
     *
     * @return Attribute<CarbonInterface|null, mixed>
     */
    protected function dueDate(): Attribute
    {
        return Attribute::make(set: fn (mixed $value): ?string => blank($value) ? null : Carbon::parse($value)->toDateString());
    }

    /**
     * Invoices a user may open (S11 review §7): no client-invoices.view = none; a role in
     * config('crm.document_visibility.client_invoices') (admin, finance, operator, technical-service) = all; anyone
     * else (sales managers) = the invoices of orders they can see (order scope), and (S14) of service tickets they can
     * see (ticket scope). Out of scope = 404.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->can('client-invoices.view')) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (self::seesAll($user)) {
            return;
        }

        // S14: a service-ticket invoice has no order; it follows the ticket's scope.
        $query->where(fn (Builder $query) => $query
            ->whereIn($query->qualifyColumn('order_id'), Order::query()->visibleTo($user)->select('id'))
            ->orWhereIn($query->qualifyColumn('service_ticket_id'), ServiceTicket::query()->visibleTo($user)->select('id')));
    }

    public function isVisibleTo(User $user): bool
    {
        if (! $user->can('client-invoices.view')) {
            return false;
        }

        if (self::seesAll($user)) {
            return true;
        }

        if ($this->order !== null) {
            return $this->order->isVisibleTo($user);
        }

        return $this->serviceTicket !== null && $this->serviceTicket->isVisibleTo($user);
    }

    public static function seesAll(User $user): bool
    {
        return $user->hasAnyRole(config('crm.document_visibility.client_invoices', []));
    }

    /**
     * Issued or partly paid, and Tashkent today is after the due date (no grace, user 2026-11-12).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function overdue(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), self::OPEN_STATUSES)
            ->where($query->qualifyColumn('due_date'), '<', today()->toDateString());
    }

    /**
     * Not cancelled (deleted drafts are excluded by the soft-delete scope): the invoice holds its delivery / services.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), '!=', ClientInvoiceStatus::Cancelled);
    }

    /**
     * S13b "Rejected" filter: the invoice's own current e-document, or its delivery's, was rejected by the client.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function eDocumentRejected(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereIn($query->qualifyColumn('id'), self::rejectedEDocumentHostIds())
            ->orWhereIn($query->qualifyColumn('delivery_id'), Delivery::rejectedEDocumentHostIds()));
    }

    /**
     * Pushes that keep failing ("1C problem", from the first failure).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function oneCProblem(Builder $query): void
    {
        // One definition with the 1C column, ?sync= and the sync page counts (S16 QA fix).
        DocumentSyncStatus::filter($query, 'problem');
    }

    /**
     * Issued invoices still waiting for 1C (incl. "Waiting for the delivery / order in 1C").
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function oneCWaiting(Builder $query): void
    {
        DocumentSyncStatus::filter($query, 'waiting');
    }

    /**
     * The invoices list search for one spelling of the term: CRM / 1C number, client name or STIR, order and delivery
     * number.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function listSearch(Builder $query, string $term): void
    {
        $query->where(fn (Builder $query) => $query
            ->where($query->qualifyColumn('number'), 'like', "%{$term}%")
            ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'external_1c_number', $term))
            ->orWhereIn($query->qualifyColumn('company_id'), Company::query()->search($term)->select('id'))
            ->orWhereIn($query->qualifyColumn('order_id'), Order::query()->where('number', 'like', "%{$term}%")->select('id'))
            ->orWhereIn($query->qualifyColumn('delivery_id'), Delivery::query()->where('number', 'like', "%{$term}%")->select('id')));
    }

    public function isDraft(): bool
    {
        return $this->status === ClientInvoiceStatus::Draft;
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true) && $this->due_date !== null && $this->due_date->lt(today());
    }

    /**
     * Whole days past the due date (0 when not overdue).
     */
    public function overdueDays(): int
    {
        return $this->isOverdue() ? (int) $this->due_date->diffInDays(today()) : 0;
    }

    /**
     * The due date to show: a draft whose date nobody picked gets the date Issue would set today (D1: issue day +
     * terms); a hand-picked one and issued invoices keep the stored date (QA M2).
     */
    public function effectiveDueDate(): ?CarbonInterface
    {
        if ($this->isDraft() && ! $this->due_date_manual) {
            return InvoiceBilling::dueDate($this->order, $this->company, today())['date'];
        }

        return $this->due_date;
    }

    public function remaining(): float
    {
        return max(0.0, (float) $this->total - (float) $this->paid_total);
    }

    /**
     * A cancelled invoice 1C already has: the CRM never sends the cancellation, so staff cancel it in 1C by hand.
     */
    public function needsManualOneCCancel(): bool
    {
        return $this->status === ClientInvoiceStatus::Cancelled && filled($this->external_1c_id);
    }

    /**
     * Queued for 1C but its delivery isn't in 1C yet: "Waiting for the delivery in 1C" (review E12), never a problem.
     */
    public function awaitsDeliveryInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && $this->delivery_id !== null && blank($this->delivery?->external_1c_id);
    }

    /**
     * Queued for 1C but its order isn't in 1C yet (service invoices; a delivery invoice shows the delivery wait).
     */
    public function awaitsOrderInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && $this->delivery_id === null && $this->order_id !== null && blank($this->order?->external_1c_id);
    }

    /**
     * S14: queued for 1C but the ticket's "service parts used" document isn't in 1C yet ("Waiting for the parts in
     * 1C"), never a problem.
     */
    public function awaitsServicePartsInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && $this->service_ticket_id !== null
            && $this->serviceTicket !== null && blank($this->serviceTicket->external_1c_id) && $this->serviceTicket->hasPartsLines();
    }

    /**
     * "Qoralama" for a draft (no number yet), else the number.
     */
    public function displayNumber(): string
    {
        return $this->number ?? __('invoices.draft_label');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Delivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /**
     * @return BelongsTo<SalesContract, $this>
     */
    public function salesContract(): BelongsTo
    {
        return $this->belongsTo(SalesContract::class);
    }

    /**
     * @return BelongsTo<ServiceTicket, $this>
     */
    public function serviceTicket(): BelongsTo
    {
        return $this->belongsTo(ServiceTicket::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return HasMany<ClientInvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ClientInvoiceItem::class)->orderBy('line_no');
    }

    /**
     * @return MorphMany<PaymentAllocation, $this>
     */
    public function allocations(): MorphMany
    {
        return $this->morphMany(PaymentAllocation::class, 'allocatable');
    }

    /**
     * @return MorphToMany<Payment, $this>
     */
    public function payments(): MorphToMany
    {
        return $this->morphToMany(Payment::class, 'allocatable', 'payment_allocations')
            ->withPivot('amount')
            ->withTimestamps();
    }
}
