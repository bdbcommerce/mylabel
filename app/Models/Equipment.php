<?php

namespace App\Models;

use App\Enums\EquipmentCondition;
use App\Enums\EquipmentStatus;
use Database\Factories\EquipmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Serial-number registry: one row per physical unit (ours or a client's).
 */
#[Fillable([
    'product_id', 'model_text', 'serial_number', 'company_id', 'goods_receipt_item_id', 'delivery_item_id',
    'condition', 'status', 'sold_at', 'warranty_until', 'supplier_warranty_until', 'counter_reading',
    'notes',
])]
class Equipment extends Model
{
    /** @use HasFactory<EquipmentFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sold_at' => 'date',
            'warranty_until' => 'date',
            'supplier_warranty_until' => 'date',
            'condition' => EquipmentCondition::class,
            'status' => EquipmentStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<GoodsReceiptItem, $this>
     */
    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    /**
     * @return BelongsTo<DeliveryItem, $this>
     */
    public function deliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class);
    }

    /**
     * @return HasMany<ServiceTicket, $this>
     */
    public function serviceTickets(): HasMany
    {
        return $this->hasMany(ServiceTicket::class);
    }

    /**
     * @return HasMany<ServiceTicketItem, $this>
     */
    public function usedInServiceItems(): HasMany
    {
        return $this->hasMany(ServiceTicketItem::class);
    }
}
