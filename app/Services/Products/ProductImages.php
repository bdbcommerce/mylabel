<?php

namespace App\Services\Products;

use App\Enums\DrawingView;
use App\Enums\ImageSource;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Product photos (2026-10-29; CRM-owned, read by the storefront). Keeps exactly one main
 * photo per product that has any: the first upload becomes main, "Set as main" moves the flag, deleting the main
 * promotes the next in order. Order is sort_order (0, 1, 2, ... re-numbered on every change). Files live on the
 * public disk under products/{product id}/.
 *
 * Auto-drawn images (S11b, source = auto, ProductDrawings) are never moved, set as main, edited or deleted here; uploads
 * come first. The first upload takes main from the auto front view; deleting the last upload gives it back.
 */
class ProductImages
{
    public const MAX_KILOBYTES = 5120;

    /**
     * @var list<string>
     */
    public const MIMES = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * The public-disk folder holding every photo file of all products.
     */
    public const ROOT_DIRECTORY = 'products';

    public static function productDirectory(int $productId): string
    {
        return self::ROOT_DIRECTORY."/{$productId}";
    }

    /**
     * Remove a product's photo folder (the product was deleted for good).
     */
    public static function deleteProductDirectory(int $productId): void
    {
        Storage::disk(ProductImage::DISK)->deleteDirectory(self::productDirectory($productId));
    }

    /**
     * Store the file under products/{id}/ (a random name, or $fileName when given: the demo seeder uses fixed names so
     * a reseed overwrites its own files instead of piling up new ones) and add it as the last photo.
     */
    public function upload(Product $product, UploadedFile $file, ?string $alt = null, ?string $fileName = null): ProductImage
    {
        $path = $fileName === null
            ? $file->store(self::productDirectory($product->id), ProductImage::DISK)
            : $file->storeAs(self::productDirectory($product->id), $fileName, ProductImage::DISK);

        return DB::transaction(function () use ($product, $path, $alt): ProductImage {
            Product::query()->whereKey($product->id)->lockForUpdate()->first();
            $uploads = $product->uploadedImages();
            $hasMain = (clone $uploads)->where('is_main', true)->exists();
            $sortOrder = (clone $uploads)->exists() ? (int) (clone $uploads)->max('sort_order') + 1 : 0;

            if (! $hasMain) {
                // The auto front view was main only while there was no upload; clear it first (unique main index).
                ProductImage::query()->where('product_id', $product->id)->where('is_main', true)->update(['is_main' => false]);
            }

            return $product->images()->create([
                'path' => $path,
                'alt' => filled($alt) ? $alt : null,
                'source' => ImageSource::Upload,
                'sort_order' => $sortOrder,
                'is_main' => ! $hasMain,
            ]);
        });
    }

    public function setMain(ProductImage $image): void
    {
        self::refuseAuto($image);

        DB::transaction(function () use ($image): void {
            Product::query()->whereKey($image->product_id)->lockForUpdate()->first();
            // Clear first: the unique main_product_id index refuses two mains even for a moment.
            ProductImage::query()->where('product_id', $image->product_id)->where('is_main', true)->update(['is_main' => false]);
            ProductImage::query()->whereKey($image->id)->update(['is_main' => true]);
        });
    }

    /**
     * Move a photo one place up (-1) or down (+1) in the order.
     */
    public function move(ProductImage $image, int $direction): void
    {
        self::refuseAuto($image);

        DB::transaction(function () use ($image, $direction): void {
            Product::query()->whereKey($image->product_id)->lockForUpdate()->first();
            $ids = self::uploadIds($image->product_id);
            $from = array_search($image->id, $ids, true);
            $to = $from === false ? false : $from + ($direction < 0 ? -1 : 1);

            if ($from === false || $to < 0 || $to >= count($ids)) {
                return;
            }

            [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
            $this->renumber($ids);
        });
    }

    public function delete(ProductImage $image): void
    {
        self::refuseAuto($image);

        DB::transaction(function () use ($image): void {
            Product::query()->whereKey($image->product_id)->lockForUpdate()->first();
            $image->delete();

            $remaining = self::uploadIds($image->product_id);
            $this->renumber($remaining);

            if ($image->is_main) {
                // The next upload, else (no upload left) the auto front view.
                $next = $remaining[0] ?? ProductImage::query()->where('product_id', $image->product_id)
                    ->where('source', ImageSource::Auto->value)->where('view', DrawingView::Front->value)->value('id');

                if ($next !== null) {
                    ProductImage::query()->whereKey($next)->update(['is_main' => true]);
                }
            }
        });

        Storage::disk(ProductImage::DISK)->delete($image->path);
    }

    public function updateAlt(ProductImage $image, ?string $alt): void
    {
        self::refuseAuto($image);

        $image->update(['alt' => filled($alt) ? trim($alt) : null]);
    }

    /**
     * Uploaded photo ids of a product in their order.
     *
     * @return list<int>
     */
    private static function uploadIds(int $productId): array
    {
        return ProductImage::query()->where('product_id', $productId)->where('source', ImageSource::Upload->value)
            ->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
    }

    /**
     * Drawn images change only through ProductDrawings (category setting, product tick, specs).
     */
    private static function refuseAuto(ProductImage $image): void
    {
        if ($image->isAuto()) {
            throw new InvalidArgumentException('Auto-drawn images cannot be changed one by one.');
        }
    }

    /**
     * @param  list<int>  $ids  image ids in their new order
     */
    private function renumber(array $ids): void
    {
        foreach ($ids as $position => $id) {
            ProductImage::query()->whereKey($id)->update(['sort_order' => $position]);
        }
    }
}
