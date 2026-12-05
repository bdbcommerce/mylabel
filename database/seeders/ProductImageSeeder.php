<?php

namespace Database\Seeders;

use App\Enums\ProductStatus;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Products\ProductImages;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;

/**
 * Placeholder product photos for the demo data (2026-10-29; local / testing only since 2026-12-05; after SampleDataSeeder): two plain PNGs (grey and a
 * MyLabel orange block with a charcoal band) for the first 8 active products, stored through
 * ProductImages like a CRM upload. Needs GD; without it nothing is seeded. A no-op once any photo exists.
 */
class ProductImageSeeder extends Seeder
{
    public function run(ProductImages $images): void
    {
        if (! extension_loaded('gd') || ProductImage::query()->exists()) {
            return;
        }

        // Nothing is deleted: every local database shares the public disk (QA 2026-10-30). Seeded files get fixed names
        // (seed-1.png, seed-2.png per product), so a reseed overwrites its own files instead of adding new ones.
        $products = Product::query()->where('status', ProductStatus::Active)->orderBy('id')->limit(8)->get();

        foreach ($products as $index => $product) {
            foreach ([[0xF2, 0x6B, 0x1D], [0xDD, 0xDA, 0xD3]] as $variant => $colour) {
                $file = $this->placeholder($colour, $index * 2 + $variant);
                $images->upload($product, $file, $variant === 0 ? $product->name : null, 'seed-'.($variant + 1).'.png');
                @unlink($file->getPathname());
            }
        }
    }

    /**
     * @param  array{int, int, int}  $colour
     */
    private function placeholder(array $colour, int $seed): UploadedFile
    {
        $image = imagecreatetruecolor(800, 600);
        imagefill($image, 0, 0, imagecolorallocate($image, 0xF6, 0xF5, 0xF2));
        imagefilledrectangle($image, 120, 90 + ($seed % 4) * 10, 680, 510, imagecolorallocate($image, ...$colour));
        imagefilledrectangle($image, 120, 450, 680, 510, imagecolorallocate($image, 0x23, 0x26, 0x2B));

        $path = tempnam(sys_get_temp_dir(), 'pimg');
        imagepng($image, $path);
        imagedestroy($image);

        return new UploadedFile($path, "placeholder-{$seed}.png", 'image/png', null, true);
    }
}
