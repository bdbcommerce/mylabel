<?php

namespace App\Console\Commands;

use App\Jobs\DrawProductImages;
use App\Models\Category;
use App\Models\Product;
use App\Services\Products\Drawings\SvgRasterizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Redraw the auto-drawn product images (S11b) now, product by product (after installing resvg, a drawing rule change
 * or a failed run). Checks `resvg --version` first. --all = every product with a typed label / ribbon / receipt spec
 * or existing drawings; --category also covers its sub-categories. Products whose drawings are off lose them.
 */
#[Signature('products:redraw {--all : Every product with a typed spec or drawings} {--product=* : Product id or SKU} {--category=* : Category id or slug, with its sub-categories}')]
#[Description('Redraw the auto-drawn label, ribbon and receipt-roll images')]
class RedrawProductImages extends Command
{
    public function handle(SvgRasterizer $rasterizer): int
    {
        $products = (array) $this->option('product');
        $categories = (array) $this->option('category');

        if (! $this->option('all') && $products === [] && $categories === []) {
            $this->error('Pass --all, --product=<id|sku> or --category=<id|slug>.');

            return self::INVALID;
        }

        // CLI output is English like the other commands; the staff-facing reason stays in the CRM.
        if ($rasterizer->problem() !== null) {
            $this->error('resvg was not found or does not run ('.config('services.resvg.binary').'). Set RESVG_BINARY (see .env.example).');

            return self::FAILURE;
        }

        $query = Product::withTrashed()
            ->where(fn (Builder $query) => $query->whereHas('labelSpec')->orWhereHas('ribbonSpec')->orWhereHas('receiptRollSpec')->orWhereHas('autoImages')->orWhereNotNull('drawing_status'));

        if ($products !== []) {
            $query->where(fn (Builder $query) => $query->whereIn('id', array_filter($products, 'ctype_digit'))->orWhereIn('sku', $products));
        }

        if ($categories !== []) {
            $ids = Category::query()->whereIn('id', array_filter($categories, 'ctype_digit'))->orWhereIn('slug', $categories)->pluck('id');
            $query->whereIn('category_id', $ids->merge(Category::query()->whereIn('parent_id', $ids)->pluck('id')));
        }

        $counts = ['ready' => 0, 'failed' => 0, 'off' => 0];

        $query->orderBy('id')->chunkById(50, function ($chunk) use (&$counts): void {
            foreach ($chunk as $product) {
                DrawProductImages::dispatchSync($product->id);
                $status = $product->fresh()?->drawing_status?->value;
                $counts[$status === 'ready' ? 'ready' : ($status === 'failed' ? 'failed' : 'off')]++;

                if ($status === 'failed') {
                    $this->warn("{$product->sku}: drawing failed (the reason is on the CRM product page).");
                }
            }
        });

        $this->info("Drawn: {$counts['ready']}, failed: {$counts['failed']}, no drawings: {$counts['off']}.");

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
