<?php

namespace App\Services\Products\Drawings;

use App\Enums\DrawingStatus;
use App\Enums\DrawingView;
use App\Enums\ImageSource;
use App\Jobs\DrawProductImages;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ReceiptRollSpec;
use App\Models\RibbonSpec;
use App\Services\Products\ProductImages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Auto-drawn product images (S11b, user 2026-11-14): which products get them, queueing a redraw when an input changed,
 * and the job's work. A product is drawn when its category's effective setting is on, its "Don't draw images" tick is
 * off and it has a typed label / ribbon / receipt-roll spec (first match in that order). Files are
 * products/{id}/auto/{view}-{hash}.svg + .png on the public disk, rows in product_images with source = auto, after
 * every upload; the front is main only while there is no upload. Uploaded photos are never touched.
 */
class ProductDrawings
{
    public const OFF_CATEGORY = 'category';

    public const OFF_PRODUCT = 'product';

    public const OFF_NO_SPEC = 'no_spec';

    public function __construct(
        private readonly DrawingSettings $settings,
        private readonly RollDrawer $drawer,
    ) {}

    public static function directory(int $productId): string
    {
        return ProductImages::productDirectory($productId).'/auto';
    }

    /**
     * Why $product gets no drawings (category | product | no_spec), or null when it does.
     */
    public function offReason(Product $product): ?string
    {
        $product->loadMissing(['category.parent', 'labelSpec', 'ribbonSpec', 'receiptRollSpec']);

        return match (true) {
            $product->category === null || ! $product->category->drawsImages() => self::OFF_CATEGORY,
            (bool) $product->draw_images_off => self::OFF_PRODUCT,
            $this->inputsFor($product) === null => self::OFF_NO_SPEC,
            default => null,
        };
    }

    /**
     * The drawing inputs of the saved typed spec (label → ribbon → receipt), or null when there is none / it can't
     * draw a front view.
     */
    public function inputsFor(Product $product): ?DrawingInputs
    {
        $product->loadMissing(['labelSpec', 'ribbonSpec', 'receiptRollSpec']);

        $inputs = match (true) {
            $product->labelSpec !== null => DrawingInputs::label(self::labelValues($product->labelSpec), $this->settings),
            $product->ribbonSpec !== null => DrawingInputs::ribbon(self::ribbonValues($product->ribbonSpec), $this->settings),
            $product->receiptRollSpec !== null => DrawingInputs::receipt(self::receiptValues($product->receiptRollSpec), $this->settings),
            default => null,
        };

        return $inputs?->canDrawFront() ? $inputs : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function labelValues(LabelSpec $spec): array
    {
        return $spec->only(['roll_width_mm', 'columns', 'height_mm', 'material', 'core_mm', 'labels_per_roll', 'roll_diameter_mm', 'liner_colour']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function ribbonValues(RibbonSpec $spec): array
    {
        return $spec->only(['type', 'width_mm', 'length_m', 'core_mm', 'winding', 'colour', 'core_notch', 'roll_diameter_mm']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function receiptValues(ReceiptRollSpec $spec): array
    {
        return $spec->only(['paper_width_mm', 'core_mm', 'length_m', 'outer_diameter_mm', 'paper_type']);
    }

    public function inputsFromForm(string $type, array $values): DrawingInputs
    {
        return match ($type) {
            DrawingInputs::LABEL => DrawingInputs::label($values, $this->settings),
            DrawingInputs::RIBBON => DrawingInputs::ribbon($values, $this->settings),
            default => DrawingInputs::receipt($values, $this->settings),
        };
    }

    /**
     * Whether the saved state differs from what the inputs give now (a redraw, a removal, or a retry after failure).
     */
    public function needsRedraw(Product $product): bool
    {
        if ($this->offReason($product) !== null) {
            return $product->drawing_status !== null || $product->autoImages()->exists();
        }

        return $product->drawing_status !== DrawingStatus::Ready || $product->drawing_hash !== $this->inputsFor($product)?->hash();
    }

    /**
     * Queue DrawProductImages (after commit) when something changed, or always with $force. True when queued.
     */
    public function queue(Product $product, bool $force = false): bool
    {
        if (! $force && ! $this->needsRedraw($product)) {
            return false;
        }

        Product::query()->whereKey($product->id)->update(['drawing_status' => DrawingStatus::Queued->value, 'drawing_updated_at' => now()]);
        $product->forceFill(['drawing_status' => DrawingStatus::Queued])->syncOriginalAttributes(['drawing_status']);
        DrawProductImages::dispatch($product->id)->afterCommit();

        return true;
    }

    /**
     * Queue every product of $category and of its sub-categories that inherit its setting (all of them when the
     * parent or setting changed; the hash makes unchanged ones a no-op). Returns how many were queued.
     */
    public function queueCategory(Category $category): int
    {
        $categoryIds = [$category->id, ...$category->children()->pluck('id')->all()];

        return $this->queueQuery(Product::query()->whereIn('category_id', $categoryIds));
    }

    /**
     * Queue every product with a typed spec of $types (label, ribbon, receipt) after a Settings change.
     *
     * @param  list<string>  $types
     */
    public function queueTypes(array $types): int
    {
        $relations = ['label' => 'labelSpec', 'ribbon' => 'ribbonSpec', 'receipt' => 'receiptRollSpec'];
        $query = Product::query()->where(function ($query) use ($types, $relations): void {
            foreach ($types as $type) {
                $query->orWhereHas($relations[$type]);
            }
        });

        return $this->queueQuery($query);
    }

    /**
     * @param  Builder<Product>  $query
     */
    private function queueQuery($query): int
    {
        $queued = 0;

        $query->with(['category.parent', 'labelSpec', 'ribbonSpec', 'receiptRollSpec'])->chunkById(100, function ($products) use (&$queued): void {
            foreach ($products as $product) {
                $queued += (int) $this->queue($product);
            }
        });

        return $queued;
    }

    /**
     * The job's work: remove the drawings when off; skip when the files for this hash are in place; otherwise draw,
     * rasterise and store the new set, swap the rows in one transaction and delete the old files. A failure keeps the
     * old rows and files and marks the product failed with a short reason.
     */
    public function generate(Product $product, SvgRasterizer $rasterizer): void
    {
        $product->unsetRelation('category')->unsetRelation('labelSpec')->unsetRelation('ribbonSpec')->unsetRelation('receiptRollSpec');
        $disk = Storage::disk(ProductImage::DISK);

        if ($this->offReason($product) !== null) {
            $this->remove($product);

            return;
        }

        $inputs = $this->inputsFor($product);
        $hash = $inputs->hash();
        $views = $inputs->views();
        $existing = $product->autoImages()->get();
        $inPlace = $product->drawing_hash === $hash
            && $existing->count() === count($views)
            && $existing->every(fn (ProductImage $image): bool => str_contains($image->path, "-{$hash}.") && $disk->exists($image->path) && $image->raster_path !== null && $disk->exists($image->raster_path));

        if ($inPlace) {
            $this->markState($product, DrawingStatus::Ready, $hash, null);

            return;
        }

        $directory = self::directory($product->id);
        $written = [];

        try {
            $files = [];

            foreach ($this->drawer->draw($inputs) as $view => $svg) {
                $png = $rasterizer->rasterize($svg);
                $files[$view] = ["{$directory}/{$view}-{$hash}.svg", "{$directory}/{$view}-{$hash}.png"];

                foreach ([[$files[$view][0], $svg], [$files[$view][1], $png]] as [$path, $contents]) {
                    if (! $disk->put($path, $contents)) {
                        throw new RasterizerUnavailable(__('products.drawings.errors.disk'));
                    }

                    $written[] = $path;
                }
            }
        } catch (Throwable $exception) {
            $keep = $existing->flatMap(fn (ProductImage $image): array => [$image->path, $image->raster_path])->filter()->all();
            $disk->delete(array_values(array_diff($written, $keep)));
            Log::warning('Product drawing failed', ['product_id' => $product->id, 'error' => $exception->getMessage()]);
            $this->markState($product, DrawingStatus::Failed, $product->drawing_hash, $exception instanceof RasterizerUnavailable
                ? $exception->getMessage()
                : __('products.drawings.errors.generic'));

            return;
        }

        DB::transaction(function () use ($product, $files, $hash): void {
            Product::query()->whereKey($product->id)->lockForUpdate()->first();
            ProductImage::query()->where('product_id', $product->id)->where('source', ImageSource::Auto->value)->delete();
            $hasUpload = ProductImage::query()->where('product_id', $product->id)->where('source', ImageSource::Upload->value)->exists();

            foreach ($files as $view => [$svgPath, $pngPath]) {
                $drawingView = DrawingView::from($view);
                ProductImage::query()->create([
                    'product_id' => $product->id,
                    'path' => $svgPath,
                    'raster_path' => $pngPath,
                    'source' => ImageSource::Auto,
                    'view' => $drawingView,
                    'sort_order' => $drawingView->position(),
                    'is_main' => ! $hasUpload && $drawingView === DrawingView::Front,
                ]);
            }

            $this->markState($product, DrawingStatus::Ready, $hash, null);
        });

        $keep = collect($files)->flatten()->all();
        $disk->delete(array_values(array_diff($disk->files($directory), $keep)));
    }

    /**
     * Delete the auto rows and the auto/ folder, and clear the state (category off, product tick, spec removed).
     */
    public function remove(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            Product::query()->whereKey($product->id)->lockForUpdate()->first();
            ProductImage::query()->where('product_id', $product->id)->where('source', ImageSource::Auto->value)->delete();
            $this->markState($product, null, null, null);
        });

        Storage::disk(ProductImage::DISK)->deleteDirectory(self::directory($product->id));
    }

    private function markState(Product $product, ?DrawingStatus $status, ?string $hash, ?string $error): void
    {
        $values = [
            'drawing_status' => $status?->value,
            'drawing_hash' => $hash,
            'drawing_error' => $error === null ? null : mb_substr($error, 0, 255),
            'drawing_updated_at' => now(),
        ];

        Product::query()->whereKey($product->id)->update($values);
        $product->forceFill([...$values, 'drawing_status' => $status])->syncOriginalAttributes(array_keys($values));
    }

    /**
     * The views drawn from $inputs as data: URIs for the CRM's unsaved preview (nothing is written).
     *
     * @return array<string, string> view => data URI
     */
    public function preview(DrawingInputs $inputs): array
    {
        return array_map(fn (string $svg): string => 'data:image/svg+xml;base64,'.base64_encode($svg), $this->drawer->draw($inputs));
    }
}
