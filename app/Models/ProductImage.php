<?php

namespace App\Models;

use App\Enums\DrawingView;
use App\Enums\ImageSource;
use App\Services\Products\Drawings\DrawingAlt;
use Database\Factories\ProductImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A product photo on the public disk (CRM-owned; the 1C sync never touches it). Exactly one main photo per product
 * once it has any: the DB refuses a second main (main_product_id unique), App\Services\Products\ProductImages keeps
 * one (the first upload is main, deleting the main promotes the next). Shown main first, then by sort_order.
 * Auto-drawn rows (S11b, source = auto, view front/side/roll, PNG in raster_path) come after every upload; the auto
 * front is main only while there is no upload.
 */
#[Fillable([
    'product_id', 'path', 'sort_order', 'is_main', 'alt', 'source', 'view', 'raster_path',
])]
class ProductImage extends Model
{
    /** @use HasFactory<ProductImageFactory> */
    use HasFactory;

    protected $attributes = [
        'source' => 'upload',
    ];

    public const DISK = 'public';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_main' => 'boolean',
            'sort_order' => 'integer',
            'source' => ImageSource::class,
            'view' => DrawingView::class,
        ];
    }

    /**
     * The absolute public URL (APP_URL + /storage/...; a disk without a base URL still gives an absolute one).
     */
    public function url(): string
    {
        return url(Storage::disk(self::DISK)->url($this->path));
    }

    public function isAuto(): bool
    {
        return $this->source === ImageSource::Auto;
    }

    /**
     * Alt text in $locale (default: the current one): an upload's stored alt (else the product name), a drawing's
     * text built from the product's spec (S11b §9, DrawingAlt).
     */
    public function altFor(?string $locale = null): string
    {
        return app(DrawingAlt::class)->for($this, $this->product, $locale);
    }

    /**
     * The absolute URL of a raster version (PNG) for off-page uses (og:image, JSON-LD, PDF): an auto drawing's PNG,
     * an upload's own file.
     */
    public function rasterUrl(): string
    {
        return url(Storage::disk(self::DISK)->url($this->raster_path ?? $this->path));
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
