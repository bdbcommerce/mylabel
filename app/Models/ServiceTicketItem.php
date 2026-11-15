<?php

namespace App\Models;

use App\Enums\ServiceItemKind;
use Database\Factories\ServiceTicketItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Spare part or labour line on a service ticket.
 */
#[Fillable([
    'service_ticket_id', 'line_no', 'kind', 'product_id', 'sku', 'name', 'unit', 'qty', 'unit_price',
    'vat_rate', 'line_total', 'vat_amount', 'is_billable', 'equipment_id', 'written_off_at',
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
            'vat_rate' => 'decimal:2',
            'line_total' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'is_billable' => 'boolean',
            'written_off_at' => 'datetime',
            'kind' => ServiceItemKind::class,
        ];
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
        return $this->belongsTo(Product::class);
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
     * @return HasMany<ClientInvoiceItem, $this>
     */
    public function clientInvoiceItems(): HasMany
    {
        return $this->hasMany(ClientInvoiceItem::class);
    }
}
