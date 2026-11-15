<?php

namespace App\Models;

use Database\Factories\ClientInvoiceItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Client invoice line (S11): a goods line copies one signed delivery line (accepted qty and its amounts, F12); a
 * service line carries billed_service_order_item_id (unique), so each service line of an order is billed once.
 */
#[Fillable([
    'client_invoice_id', 'line_no', 'product_id', 'sku', 'name', 'unit', 'qty', 'unit_price', 'discount_pct',
    'vat_rate', 'line_total', 'vat_amount', 'order_item_id', 'delivery_item_id', 'billed_service_order_item_id',
    'service_ticket_item_id',
])]
class ClientInvoiceItem extends Model
{
    /** @use HasFactory<ClientInvoiceItemFactory> */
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
            'discount_pct' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'line_total' => 'decimal:2',
            'vat_amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<ClientInvoice, $this>
     */
    public function clientInvoice(): BelongsTo
    {
        return $this->belongsTo(ClientInvoice::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /**
     * @return BelongsTo<DeliveryItem, $this>
     */
    public function deliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class);
    }

    /**
     * A service line (billed once, no delivery line); goods lines copy a delivery line.
     */
    public function isService(): bool
    {
        return $this->delivery_item_id === null;
    }

    /**
     * @return BelongsTo<ServiceTicketItem, $this>
     */
    public function serviceTicketItem(): BelongsTo
    {
        return $this->belongsTo(ServiceTicketItem::class);
    }
}
