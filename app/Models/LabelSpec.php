<?php

namespace App\Models;

use App\Enums\LabelMaterial;
use App\Enums\LinerColour;
use Database\Factories\LabelSpecFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * A label roll (CRM-owned). The roll (liner) width is split equally between `columns` labels across
 * (user, 2026-10-25), with the gaps and margins of config('shop.label_geometry'):
 * label width = (roll width - 2 x side margin - (N - 1) x gap) / N. Saving with only one of roll_width_mm /
 * width_mm fills in the other; a changed roll width or column count recomputes the label width; columns outside
 * config('shop.label_geometry') min/max_columns (1–6) are refused. Printer fit compares the roll width with the printer's max media width.
 */
#[Fillable([
    'product_id', 'roll_width_mm', 'columns', 'width_mm', 'height_mm', 'material', 'core_mm', 'labels_per_roll',
    'roll_diameter_mm', 'liner_colour',
])]
class LabelSpec extends Model
{
    /** @use HasFactory<LabelSpecFactory> */
    use HasFactory;

    protected $attributes = [
        'columns' => 1,
        'liner_colour' => 'light_yellow',
    ];

    protected static function booted(): void
    {
        static::saving(function (LabelSpec $spec): void {
            $columns = (int) $spec->columns;
            $geometry = config('shop.label_geometry');

            if ($columns < $geometry['min_columns'] || $columns > $geometry['max_columns']) {
                throw new InvalidArgumentException("A label roll has {$geometry['min_columns']}–{$geometry['max_columns']} labels across, not {$columns}.");
            }

            // The roll width is the stored truth (user, 2026-10-25): a new roll width or a new column count recomputes the
            // label width; only a label width given alone (or changed alone) recomputes the roll width.
            match (true) {
                $spec->roll_width_mm === null && $spec->width_mm !== null,
                $spec->exists && $spec->width_mm !== null && $spec->isDirty('width_mm') && ! $spec->isDirty(['roll_width_mm', 'columns']) => $spec->roll_width_mm = self::rollWidthFor((float) $spec->width_mm, $columns),
                $spec->roll_width_mm !== null && ($spec->width_mm === null || $spec->isDirty(['roll_width_mm', 'columns'])) => $spec->width_mm = self::labelWidthFor((float) $spec->roll_width_mm, $columns),
                default => null,
            };
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'roll_width_mm' => 'decimal:1',
            'columns' => 'integer',
            'width_mm' => 'decimal:1',
            'height_mm' => 'decimal:1',
            'material' => LabelMaterial::class,
            'core_mm' => 'decimal:1',
            'labels_per_roll' => 'integer',
            'roll_diameter_mm' => 'decimal:1',
            'liner_colour' => LinerColour::class,
        ];
    }

    /**
     * The width of each label on a roll of $rollWidthMm split into $columns: (W - 2 x side - (N - 1) x gap) / N.
     */
    public static function labelWidthFor(float $rollWidthMm, int $columns = 1): float
    {
        $geometry = config('shop.label_geometry');
        $columns = max(1, $columns);

        return round(($rollWidthMm - 2 * $geometry['side_margin_mm'] - ($columns - 1) * $geometry['gap_across_mm']) / $columns, 1);
    }

    /**
     * The roll width that holds $columns labels of $labelWidthMm across: N x w + (N - 1) x gap + 2 x side.
     */
    public static function rollWidthFor(float $labelWidthMm, int $columns = 1): float
    {
        $geometry = config('shop.label_geometry');
        $columns = max(1, $columns);

        return round($columns * $labelWidthMm + ($columns - 1) * $geometry['gap_across_mm'] + 2 * $geometry['side_margin_mm'], 1);
    }

    /**
     * Whether $columns is allowed and each label stays at least the minimum width on a roll of $rollWidthMm.
     */
    public static function isValidSplit(float $rollWidthMm, int $columns): bool
    {
        $geometry = config('shop.label_geometry');

        return $columns >= $geometry['min_columns']
            && $columns <= $geometry['max_columns']
            && self::labelWidthFor($rollWidthMm, $columns) >= $geometry['min_label_width_mm'];
    }

    /**
     * Whether this roll fits $printer: roll not wider than its max media width, an accepted core, the roll not larger
     * than its max diameter (when known), and a ribbon-printed material only on a thermal transfer printer.
     */
    public function fitsPrinter(LabelPrinterSpec $printer): bool
    {
        return (float) $this->roll_width_mm <= (float) $printer->max_media_width_mm
            && $printer->acceptsCore((float) $this->core_mm)
            && ($this->roll_diameter_mm === null || (float) $this->roll_diameter_mm <= (float) $printer->max_roll_diameter_mm)
            && (! $this->material->needsRibbon() || $printer->takesRibbon());
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
