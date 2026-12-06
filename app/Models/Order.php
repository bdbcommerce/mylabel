<?php

namespace App\Models;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DeliveryMethod;
use App\Enums\DeliveryShortReason;
use App\Enums\DeliveryStatus;
use App\Enums\OrderStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use App\Models\Concerns\HasStaffVisibility;
use App\Services\Documents\Quantity;
use App\Services\OneC\DocumentSyncStatus;
use App\Services\Search\SearchTerm;
use Carbon\CarbonInterface;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A client order being fulfilled; created from an accepted offer or directly, always with a sales contract.
 * Status changes only go through App\Services\Documents\OrderWorkflow. Orders are never deleted (a mistaken one is
 * cancelled with a reason), so numbers and contracts are never reused.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'offer_id', 'price_agreement_id', 'price_type_id',
    'contact_user_id', 'assigned_user_id', 'delivery_address_id', 'payment_terms_days', 'language', 'sales_contract_id', 'currency',
    'subtotal', 'vat_total', 'total', 'notes', 'external_1c_id', 'external_1c_number', 'sync_state',
    'synced_at', 'credit_override_by', 'credit_override_at', 'credit_approval_requested_at',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasDocumentRelations, HasFactory, HasStaffVisibility, HasUlids, SoftDeletes;

    public const VISIBILITY_SECTION = 'orders';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'payment_terms_days' => 'integer',
            'synced_at' => 'datetime',
            'credit_override_at' => 'datetime',
            'credit_approval_requested_at' => 'datetime',
            'status' => OrderStatus::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * Accepted orders with a line that was short on stock when accepted (the Backorder chip).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function backordered(Builder $query): void
    {
        $query->where('status', OrderStatus::Accepted)
            ->whereHas('items', fn (Builder $items) => $items->where('is_backorder', true));
    }

    /**
     * The orders list search for one spelling of the term (number, 1C number, client, contract number), shared with
     * the top-bar search (S9) so both always match the same orders. Callers OR it over SearchTerm::variants().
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
            ->orWhereIn($query->qualifyColumn('sales_contract_id'), SalesContract::query()->where('number', 'like', "%{$term}%")->select('id')));
    }

    /**
     * New orders with an open "Ask finance to approve" (S11 Part C): the "Credit approval asked" chip and finance's
     * Orders badge. The request closes when the order is accepted or cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function creditApprovalAsked(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), OrderStatus::New)->whereNotNull($query->qualifyColumn('credit_approval_requested_at'));
    }

    /**
     * Accepted with "Accept anyway" over the credit block (the "Accepted over credit" chip).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function acceptedOverCredit(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('credit_override_at'));
    }

    /**
     * Orders whose 1C push keeps failing (the "1C problem" chip, same as the badge).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function oneCProblem(Builder $query): void
    {
        // One definition with the 1C column, ?sync= and the sync page counts (S16 QA fix): a cancelled order is excluded.
        DocumentSyncStatus::filter($query, 'problem');
    }

    /**
     * A cancelled order 1C already has: the CRM doesn't send the cancellation (user, 2026-10-21), so staff cancel it
     * in 1C by hand.
     */
    public function needsManualOneCCancel(): bool
    {
        return $this->status === OrderStatus::Cancelled && filled($this->external_1c_id);
    }

    /**
     * Why the order can't be cancelled now, or null: a client invoice, a pending delivery (named, so staff cancel it
     * first, F13) or a completed delivery the client accepted goods from. A completed delivery with nothing accepted
     * (everything refused) doesn't block: no goods reached the client and nothing went to 1C.
     */
    public function cancelBlockedReason(): ?string
    {
        $invoice = $this->clientInvoices()->where('status', '!=', ClientInvoiceStatus::Cancelled)->orderBy('created_at')->first(['id', 'number', 'status']);

        if ($invoice !== null) {
            return __('orders.errors.cancel_has_invoice', ['number' => $invoice->displayNumber()]);
        }

        $pending = $this->deliveries()->where('status', DeliveryStatus::Pending)->orderBy('created_at')->value('number');

        if ($pending !== null) {
            return __('orders.errors.cancel_has_pending_delivery', ['number' => $pending]);
        }

        $shipped = $this->deliveries()->completed()
            ->whereHas('items', fn (Builder $items) => $items->where('qty_accepted', '>', 0))
            ->orderBy('created_at')->value('number');

        return $shipped === null ? null : __('orders.errors.cancel_has_delivery', ['number' => $shipped]);
    }

    /**
     * S13b "Rejected" filter: a current e-document of one of the order's deliveries or invoices was rejected.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function eDocumentRejected(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereIn($query->qualifyColumn('id'), Delivery::query()->whereIn('id', Delivery::rejectedEDocumentHostIds())->select('order_id'))
            ->orWhereIn($query->qualifyColumn('id'), ClientInvoice::query()->eDocumentRejected()->select('order_id')));
    }

    /**
     * Accepted orders with at least one completed delivery: "Partly delivered n/m" and its list filter (S10 F2).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function partlyDelivered(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), OrderStatus::Accepted)
            ->whereHas('deliveries', fn (Builder $deliveries) => $deliveries->completed());
    }

    /**
     * Per order line (keyed by order_items.id), in the line's unit (S10 F5): ordered (after any reduction), on
     * pending deliveries, accepted on completed deliveries, refused (information only, already back in open) and
     * open = ordered − accepted − pending. Services have no deliveries: open = ordered, goods = false.
     *
     * @return array<int, array{line_no: int, goods: bool, unit: string, ordered: float, pending: float, accepted: float, refused: float, open: float}>
     */
    public function lineQuantities(): array
    {
        $this->loadMissing('items.product');

        $rows = DeliveryItem::query()
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->where('deliveries.order_id', $this->getKey())
            ->whereNull('deliveries.deleted_at')
            ->whereIn('deliveries.status', [DeliveryStatus::Pending->value, DeliveryStatus::Delivered->value, DeliveryStatus::Partial->value])
            ->get(['delivery_items.order_item_id', 'deliveries.status', 'delivery_items.qty', 'delivery_items.qty_accepted']);

        $sums = [];

        foreach ($rows as $row) {
            $sum = $sums[$row->order_item_id] ??= ['pending' => 0, 'accepted' => 0, 'refused' => 0];
            $qty = Quantity::milli($row->qty);

            if ($row->getAttribute('status') === DeliveryStatus::Pending->value) {
                $sum['pending'] += $qty;
            } else {
                $accepted = Quantity::milli($row->qty_accepted);
                $sum['accepted'] += $accepted;
                $sum['refused'] += $qty - $accepted;
            }

            $sums[$row->order_item_id] = $sum;
        }

        $lines = [];

        foreach ($this->items as $item) {
            $sum = $sums[$item->id] ?? ['pending' => 0, 'accepted' => 0, 'refused' => 0];
            $ordered = Quantity::milli($item->qty);

            $lines[$item->id] = [
                'line_no' => (int) $item->line_no,
                'goods' => $item->isGoods(),
                'unit' => (string) $item->unit,
                'ordered' => Quantity::fromMilli($ordered),
                'pending' => Quantity::fromMilli($sum['pending']),
                'accepted' => Quantity::fromMilli($sum['accepted']),
                'refused' => Quantity::fromMilli($sum['refused']),
                'open' => Quantity::fromMilli($ordered - $sum['accepted'] - $sum['pending']),
            ];
        }

        return $lines;
    }

    /**
     * "Partly delivered n/m": goods lines fully accepted out of all goods lines (services excluded, F2/F4).
     *
     * @return array{done: int, total: int}
     */
    public function deliveryProgress(): array
    {
        $goods = array_filter($this->lineQuantities(), fn (array $line): bool => $line['goods']);
        $done = array_filter($goods, fn (array $line): bool => Quantity::milli($line['accepted']) >= Quantity::milli($line['ordered']));

        return ['done' => count($done), 'total' => count($goods)];
    }

    /**
     * An order with lines but no goods line (services / SaaS only): finished with "Mark as completed" (S10 decision 8).
     */
    public function isServiceOnly(): bool
    {
        $this->loadMissing('items.product');

        return $this->items->isNotEmpty() && ! $this->items->contains(fn (OrderItem $item): bool => $item->isGoods());
    }

    /**
     * The read-only "Deliveries" panel section of the order page (F31): what sales managers, finance and operator
     * see through the order (no delivery links, no photos), newest first.
     *
     * @return list<array{id: string, number: string, status: DeliveryStatus, method: DeliveryMethod, planned_at: ?CarbonInterface, delivered_at: ?CarbonInterface, courier: ?string, recipient: ?string, reason_code: ?DeliveryShortReason, reason_text: ?string, sync_state: ?SyncState, awaits_order_in_1c: bool, lines: list<array{line_no: int, sku: ?string, name: string, unit: string, qty: float, accepted: ?float}>}>
     */
    public function deliverySummary(): array
    {
        return $this->deliveries()->with(['items.orderItem', 'courier'])->latest()->get()
            ->map(fn (Delivery $delivery): array => [
                'id' => $delivery->id,
                'number' => $delivery->number,
                'status' => $delivery->status,
                'method' => $delivery->method,
                'planned_at' => $delivery->planned_at,
                'delivered_at' => $delivery->delivered_at,
                'courier' => $delivery->courier?->name,
                'recipient' => $delivery->recipient_name,
                'reason_code' => $delivery->partial_reason_code,
                'reason_text' => $delivery->partial_reason_text,
                'sync_state' => $delivery->sync_state,
                'awaits_order_in_1c' => $delivery->setRelation('order', $this)->awaitsOrderInOneC(),
                'lines' => $delivery->items->map(fn (DeliveryItem $item): array => [
                    'line_no' => (int) ($item->orderItem?->line_no ?? $item->line_no),
                    'sku' => $item->orderItem?->sku,
                    'name' => (string) $item->orderItem?->name,
                    'unit' => (string) $item->orderItem?->unit,
                    'qty' => (float) $item->qty,
                    'accepted' => $item->qty_accepted === null ? null : (float) $item->qty_accepted,
                ])->values()->all(),
            ])->values()->all();
    }

    /**
     * Number of lines flagged short at acceptance.
     */
    public function shortLinesCount(): int
    {
        return $this->relationLoaded('items')
            ? $this->items->where('is_backorder', true)->count()
            : $this->items()->where('is_backorder', true)->count();
    }

    /**
     * @return BelongsTo<Offer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /**
     * @return BelongsTo<SalesContract, $this>
     */
    public function salesContract(): BelongsTo
    {
        return $this->belongsTo(SalesContract::class);
    }

    /**
     * @return BelongsTo<PriceAgreement, $this>
     */
    public function priceAgreement(): BelongsTo
    {
        return $this->belongsTo(PriceAgreement::class);
    }

    /**
     * @return BelongsTo<PriceType, $this>
     */
    public function priceType(): BelongsTo
    {
        return $this->belongsTo(PriceType::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contact_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * @return BelongsTo<CompanyAddress, $this>
     */
    public function deliveryAddress(): BelongsTo
    {
        return $this->belongsTo(CompanyAddress::class, 'delivery_address_id');
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('line_no');
    }

    /**
     * @return HasMany<Delivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * @return HasMany<ClientInvoice, $this>
     */
    public function clientInvoices(): HasMany
    {
        return $this->hasMany(ClientInvoice::class);
    }
}
