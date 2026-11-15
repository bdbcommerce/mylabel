<?php

namespace App\Models;

use App\Enums\PrintMethod;
use App\Enums\RibbonWinding;
use Database\Factories\LabelPrinterSpecFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Media limits of a label printer (CRM-owned): print method, dpi, widest roll, accepted label cores, largest roll
 * and, for thermal transfer printers, the ribbon limits. LabelSpec / RibbonSpec::fitsPrinter() use them.
 */
#[Fillable([
    'product_id', 'print_method', 'dpi', 'max_print_width_mm', 'max_media_width_mm', 'accepted_core_mm',
    'max_roll_diameter_mm', 'ribbon_max_width_mm', 'ribbon_max_length_m', 'ribbon_core_mm', 'ribbon_windings',
])]
class LabelPrinterSpec extends Model
{
    /** @use HasFactory<LabelPrinterSpecFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'print_method' => PrintMethod::class,
            'dpi' => 'integer',
            'max_print_width_mm' => 'decimal:1',
            'max_media_width_mm' => 'decimal:1',
            'accepted_core_mm' => 'array',
            'max_roll_diameter_mm' => 'decimal:1',
            'ribbon_max_width_mm' => 'decimal:1',
            'ribbon_max_length_m' => 'decimal:1',
            'ribbon_core_mm' => 'decimal:1',
            'ribbon_windings' => 'array',
        ];
    }

    public function takesRibbon(): bool
    {
        return $this->print_method === PrintMethod::ThermalTransfer;
    }

    public function acceptsCore(float $coreMm): bool
    {
        return collect($this->accepted_core_mm ?? [])->contains(fn ($accepted): bool => abs((float) $accepted - $coreMm) < 0.05);
    }

    public function acceptsWinding(RibbonWinding $winding): bool
    {
        return in_array($winding->value, $this->ribbon_windings ?? [], true);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
