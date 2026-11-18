<?php

namespace App\Models;

use App\Enums\InvestmentCarryKind;
use App\Enums\InvestmentCarryStatus;
use Database\Factories\InvestmentCarryItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Funded value crossing periods (S12b review §8.2–§8.5): unsold goods, a pending (not fully paid) sale, or an
 * adjustment. Original landed unit cost, frozen funded fraction. Schema only in Part A.
 */
#[Fillable([
    'kind', 'status', 'chain_root_id', 'from_agreement_id', 'to_agreement_id', 'created_in_settlement_id', 'settled_in_id',
    'product_id', 'goods_receipt_item_id', 'delivery_item_id', 'order_item_id', 'client_invoice_id', 'received_at', 'qty',
    'landed_unit_cost', 'cost_total', 'revenue_net', 'amount', 'funded_fraction', 'note',
])]
class InvestmentCarryItem extends Model
{
    /** @use HasFactory<InvestmentCarryItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => InvestmentCarryKind::class,
            'status' => InvestmentCarryStatus::class,
            'received_at' => 'datetime',
            'qty' => 'decimal:3',
            'landed_unit_cost' => 'decimal:2',
            'cost_total' => 'decimal:2',
            'revenue_net' => 'decimal:2',
            'amount' => 'decimal:2',
            'funded_fraction' => 'decimal:6',
            'taken_over_at' => 'datetime',
        ];
    }

    /**
     * Months unsold, or days the invoice of a pending sale is overdue, from which an item is "aged" (§8.9 guidance).
     */
    public const AGED_UNSOLD_MONTHS = 12;

    public const AGED_OVERDUE_DAYS = 90;

    /**
     * Aged open items (finance's queue, a hint for a write-off proposal, never a block).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function aged(Builder $query): void
    {
        $query->where('status', InvestmentCarryStatus::Open)->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('kind', InvestmentCarryKind::Unsold)
                ->where('received_at', '<', now()->subMonthsNoOverflow(self::AGED_UNSOLD_MONTHS)))
            ->orWhere(fn (Builder $query) => $query->where('kind', InvestmentCarryKind::PendingSale)
                ->whereHas('clientInvoice', fn (Builder $query) => $query->whereIn('status', ClientInvoice::OPEN_STATUSES)
                    ->where('due_date', '<', today()->subDays(self::AGED_OVERDUE_DAYS)->toDateString()))));
    }

    /**
     * @return BelongsTo<DeliveryItem, $this>
     */
    public function deliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class);
    }

    /**
     * @return BelongsTo<ClientInvoice, $this>
     */
    public function clientInvoice(): BelongsTo
    {
        return $this->belongsTo(ClientInvoice::class);
    }

    /**
     * @return BelongsTo<InvestmentAgreement, $this>
     */
    public function fromAgreement(): BelongsTo
    {
        return $this->belongsTo(InvestmentAgreement::class, 'from_agreement_id');
    }

    /**
     * @return BelongsTo<InvestmentAgreement, $this>
     */
    public function toAgreement(): BelongsTo
    {
        return $this->belongsTo(InvestmentAgreement::class, 'to_agreement_id');
    }

    /**
     * @return BelongsTo<InvestmentSettlement, $this>
     */
    public function createdInSettlement(): BelongsTo
    {
        return $this->belongsTo(InvestmentSettlement::class, 'created_in_settlement_id');
    }

    /**
     * @return BelongsTo<InvestmentSettlement, $this>
     */
    public function settledIn(): BelongsTo
    {
        return $this->belongsTo(InvestmentSettlement::class, 'settled_in_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<GoodsReceiptItem, $this>
     */
    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    /**
     * @return HasMany<InvestmentCarryWriteoff, $this>
     */
    public function writeoffs(): HasMany
    {
        return $this->hasMany(InvestmentCarryWriteoff::class);
    }

    /**
     * Write-off proposals and decisions (S12b §8.9).
     *
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }

    /**
     * The agreement holding it now: the renewal it moved to, else the one it came from (run-off).
     */
    public function holderId(): string
    {
        return (string) ($this->to_agreement_id ?? $this->from_agreement_id);
    }
}
