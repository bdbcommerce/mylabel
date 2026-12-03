<?php

namespace App\Models;

use App\Enums\PriceSource;
use App\Enums\ReservationStatus;
use App\Enums\ServiceItemKind;
use Database\Factories\ServiceTicketItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A line on a service ticket (S14 Q6): always a CRM product synced from 1C. A goods product is a part (reserved from
 * stock, short = "waiting for parts", sent to 1C on the parts document at close); a service product is labour (billed,
 * never reserved). kind is derived from the product. Billable = the client pays it (paid tickets; warranty and
 * internal lines never are).
 */
#[Fillable([
    'service_ticket_id', 'line_no', 'kind', 'product_id', 'sku', 'name', 'unit', 'qty', 'unit_price', 'list_unit_price', 'discount_pct',
    'price_source', 'vat_rate', 'line_total', 'vat_amount', 'is_billable', 'non_billable_reason', 'equipment_id',
    'short_since', 'written_off_at',
])]
class ServiceTicketItem extends Model
{
    /** @use HasFactory<ServiceTicketItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'list_unit_price' => 'decimal:2',
            'discount_pct' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'line_total' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'is_billable' => 'boolean',
            'short_since' => 'datetime',
            'written_off_at' => 'datetime',
            'kind' => ServiceItemKind::class,
            'price_source' => PriceSource::class,
        ];
    }

    public function isGoods(): bool
    {
        return $this->kind === ServiceItemKind::Part;
    }

    public function isShort(): bool
    {
        return $this->short_since !== null;
    }

    /**
     * @return BelongsTo<ServiceTicket, $this>
     */
    public function serviceTicket(): BelongsTo
    {
        return $this->belongsTo(ServiceTicket::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Equipment, $this>
     */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /**
     * @return MorphMany<StockReservation, $this>
     */
    public function reservations(): MorphMany
    {
        return $this->morphMany(StockReservation::class, 'reservable');
    }

    /**
     * @return MorphMany<StockReservation, $this>
     */
    public function activeReservations(): MorphMany
    {
        return $this->reservations()->where('status', ReservationStatus::Active);
    }

    /**
     * @return HasMany<ClientInvoiceItem, $this>
     */
    public function clientInvoiceItems(): HasMany
    {
        return $this->hasMany(ClientInvoiceItem::class);
    }
}
