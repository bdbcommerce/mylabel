<?php

namespace App\Models;

use App\Enums\CoreNotch;
use App\Enums\RibbonColour;
use App\Enums\RibbonType;
use App\Enums\RibbonWinding;
use Database\Factories\RibbonSpecFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A thermal transfer ribbon (CRM-owned): ink type, width, length, core and winding (IN/OUT).
 */
#[Fillable([
    'product_id', 'type', 'width_mm', 'length_m', 'core_mm', 'winding', 'colour', 'core_notch', 'roll_diameter_mm',
])]
class RibbonSpec extends Model
{
    /** @use HasFactory<RibbonSpecFactory> */
    use HasFactory;

    protected $attributes = [
        'colour' => 'black',
        'core_notch' => 'none',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => RibbonType::class,
            'width_mm' => 'decimal:1',
            'length_m' => 'decimal:1',
            'core_mm' => 'decimal:1',
            'winding' => RibbonWinding::class,
            'colour' => RibbonColour::class,
            'core_notch' => CoreNotch::class,
            'roll_diameter_mm' => 'decimal:1',
        ];
    }

    /**
     * Whether this ribbon fits $printer: a thermal transfer printer whose ribbon limits allow the width and length,
     * with the same core and a winding it takes.
     */
    public function fitsPrinter(LabelPrinterSpec $printer): bool
    {
        return $printer->takesRibbon()
            && (float) $this->width_mm <= (float) $printer->ribbon_max_width_mm
            && (float) $this->length_m <= (float) $printer->ribbon_max_length_m
            && abs((float) $this->core_mm - (float) $printer->ribbon_core_mm) < 0.05
            && $printer->acceptsWinding($this->winding);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
