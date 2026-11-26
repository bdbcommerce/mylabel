<?php

namespace App\Models;

use App\Enums\EquipmentCondition;
use App\Enums\EquipmentManualTask;
use App\Enums\EquipmentOrigin;
use App\Enums\EquipmentStatus;
use App\Enums\EquipmentTestDecision;
use App\Enums\SerialConflictKind;
use App\Enums\ServiceTicketStatus;
use Carbon\CarbonInterface;
use Database\Factories\EquipmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Serial-number registry: one row per physical unit (ours or a client's). S14: a completed delivery marks its serials
 * sold (warranty = sale date + the product's warranty_months − 1 day, frozen); the warranty follows the unit whoever
 * brings it in (R4). Every change is logged in document_status_history (alias equipment) by
 * App\Services\ServiceTickets\EquipmentRegister; a unit is never deleted once a ticket or a delivery refers to it.
 */
#[Fillable([
    'product_id', 'model_text', 'serial_number', 'serial_normalized', 'company_id', 'goods_receipt_item_id', 'delivery_item_id',
    'condition', 'status', 'origin', 'sold_at', 'warranty_until', 'warranty_source_note', 'supplier_warranty_until',
    'counter_reading', 'notes', 'tested_at', 'test_failed_at', 'test_decision', 'test_decided_at',
    'serial_conflict_kind', 'serial_conflict_delivery_item_id', 'serial_conflict_at', 'stock_returns',
    'returned_to_stock_at', 'manual_1c_reminder', 'manual_1c_done_at', 'manual_1c_done_by',
])]
class Equipment extends Model
{
    /** @use HasFactory<EquipmentFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The database defaults, so a unit built in memory reads the same as a stored one.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['origin' => 'manual', 'stock_returns' => 0];

    /**
     * serial_normalized always follows serial_number (S12 G22: unique per product + normalised serial, the same
     * normalisation as delivery serials).
     */
    protected static function booted(): void
    {
        static::saving(function (Equipment $equipment): void {
            $equipment->serial_normalized = self::normalizeSerial((string) $equipment->serial_number);
        });
    }

    public static function normalizeSerial(string $serial): string
    {
        return DeliveryItemSerial::normalize($serial);
    }

    /**
     * Warranty end for a sale on $soldOn (review §2): + the product's months − 1 day (as agreements). No months on the
     * product = no warranty data (null); 0 months = already ended (the day before the sale).
     */
    public static function warrantyEnd(?Product $product, CarbonInterface $soldOn): ?Carbon
    {
        if ($product?->warranty_months === null) {
            return null;
        }

        return Carbon::parse($soldOn->toDateString())->addMonthsNoOverflow((int) $product->warranty_months)->subDay();
    }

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
            'tested_at' => 'datetime',
            'test_failed_at' => 'datetime',
            'test_decided_at' => 'datetime',
            'serial_conflict_at' => 'datetime',
            'returned_to_stock_at' => 'datetime',
            'manual_1c_done_at' => 'datetime',
            'condition' => EquipmentCondition::class,
            'status' => EquipmentStatus::class,
            'origin' => EquipmentOrigin::class,
            'test_decision' => EquipmentTestDecision::class,
            'serial_conflict_kind' => SerialConflictKind::class,
            'manual_1c_reminder' => EquipmentManualTask::class,
        ];
    }

    /**
     * Under warranty on $day (Tashkent today by default): warranty_until on or after it.
     */
    public function isUnderWarranty(?CarbonInterface $day = null): bool
    {
        return $this->warranty_until !== null && $this->warranty_until->gte(($day ?? today())->copy()->startOfDay());
    }

    /**
     * Held after a failed pre-sale test with no decision yet (R12).
     */
    public function awaitsTestDecision(): bool
    {
        return $this->test_failed_at !== null && $this->test_decision === null && $this->status === EquipmentStatus::Reserved;
    }

    public function hasSerialConflict(): bool
    {
        return $this->serial_conflict_kind !== null;
    }

    public function hasManualOneCTask(): bool
    {
        return $this->manual_1c_reminder !== null && $this->manual_1c_done_at === null;
    }

    public function displayName(): string
    {
        return $this->product?->name ?? $this->model_text ?? '—';
    }

    public function openTicket(): ?ServiceTicket
    {
        return $this->serviceTickets()->whereIn('status', ServiceTicketStatus::open())->first();
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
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
     * @return BelongsTo<DeliveryItem, $this>
     */
    public function serialConflictDeliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class, 'serial_conflict_delivery_item_id');
    }

    /**
     * @return HasMany<ServiceTicket, $this>
     */
    public function serviceTickets(): HasMany
    {
        return $this->hasMany(ServiceTicket::class);
    }

    /**
     * The unit's newest service ticket (the register's "Oxirgi ariza" column).
     *
     * @return HasOne<ServiceTicket, $this>
     */
    public function latestServiceTicket(): HasOne
    {
        return $this->hasOne(ServiceTicket::class)->latestOfMany('created_at');
    }

    /**
     * @return HasMany<ServiceTicketItem, $this>
     */
    public function usedInServiceItems(): HasMany
    {
        return $this->hasMany(ServiceTicketItem::class);
    }

    /**
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }
}
