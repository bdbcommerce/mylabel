<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Models\Product;
use App\Services\Products\Drawings\ProductDrawings;
use App\Services\Products\Drawings\SvgRasterizer;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * (Re)draws one product's auto images (S11b): ProductDrawings::generate(). Unique per product until it starts, so a
 * burst of saves queues one run, and a change made while it runs queues the next. It reads the product as it is
 * when it runs.
 */
class DrawProductImages implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public function __construct(public int $productId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return (string) $this->productId;
    }

    public function handle(ProductDrawings $drawings, SvgRasterizer $rasterizer): void
    {
        $product = Product::withTrashed()->find($this->productId);

        if ($product !== null) {
            $drawings->generate($product, $rasterizer);
        }
    }
}
