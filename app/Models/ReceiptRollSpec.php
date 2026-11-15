<?php

namespace App\Models;

use App\Enums\PaperType;
use Database\Factories\ReceiptRollSpecFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A receipt-paper roll (S11b, CRM-owned, never synced): paper width, inner core (null = coreless), length and/or outer
 * diameter (at least one), paper type. Edited on the CRM product page where the category uses the receipt.* spec fields.
 */
#[Fillable([
    'product_id', 'paper_width_mm', 'core_mm', 'length_m', 'outer_diameter_mm', 'paper_type',
])]
class ReceiptRollSpec extends Model
{
    /** @use HasFactory<ReceiptRollSpecFactory> */
    use HasFactory;

    protected $attributes = [
        'paper_type' => 'thermal',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'paper_width_mm' => 'decimal:1',
            'core_mm' => 'decimal:1',
            'length_m' => 'decimal:1',
            'outer_diameter_mm' => 'decimal:1',
            'paper_type' => PaperType::class,
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
