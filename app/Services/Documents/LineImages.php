<?php

namespace App\Services\Documents;

use App\Models\ProductImage;
use GdImage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Small product images for document lines (S11b Q7: the offer template's "Mahsulot rasmlari" tick, off by default;
 * offers, the order print and the customer offer page follow it). Each line shows its product's main image: an
 * uploaded photo if there is one, else the drawn front view. The PDF gets a PNG thumbnail as a data: URI (dompdf
 * fetches nothing; drawings use their PNG, never the SVG); web pages get the image URL.
 */
class LineImages
{
    /** Longest side of a PDF thumbnail in px (shown at 36 px; 2× for print sharpness, then some). */
    public const THUMBNAIL_PX = 96;

    /**
     * line id => image src, for the lines whose product has an image.
     *
     * @param  Collection<int, object>  $items  offer / order items with product_id
     * @return array<int, string>
     */
    public static function for(Collection $items, bool $forPdf): array
    {
        $productIds = $items->pluck('product_id')->filter()->unique()->values()->all();

        if ($productIds === []) {
            return [];
        }

        $mains = ProductImage::query()->whereIn('product_id', $productIds)->where('is_main', true)->get()->keyBy('product_id');
        $sources = [];

        foreach ($items as $item) {
            $image = $mains->get($item->product_id);
            $src = $image === null ? null : ($forPdf ? self::thumbnail($image) : $image->url());

            if ($src !== null) {
                $sources[$item->id] = $src;
            }
        }

        return $sources;
    }

    /**
     * A PNG data: URI of the image scaled to THUMBNAIL_PX on a white background (drawings from their PNG), or null
     * when the file is missing or can't be read.
     */
    public static function thumbnail(ProductImage $image): ?string
    {
        $path = $image->isAuto() ? $image->raster_path : $image->path;
        $disk = Storage::disk(ProductImage::DISK);

        if ($path === null || ! $disk->exists($path)) {
            return null;
        }

        $source = @imagecreatefromstring((string) $disk->get($path));

        if (! $source instanceof GdImage) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::THUMBNAIL_PX / max($width, $height, 1));
        $thumbWidth = max(1, (int) round($width * $scale));
        $thumbHeight = max(1, (int) round($height * $scale));
        // A square white canvas with the image centred, so the fixed 36 × 36 px cell never stretches it.
        $side = max($thumbWidth, $thumbHeight);
        $thumb = imagecreatetruecolor($side, $side);
        imagefill($thumb, 0, 0, (int) imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $source, intdiv($side - $thumbWidth, 2), intdiv($side - $thumbHeight, 2), 0, 0, $thumbWidth, $thumbHeight, $width, $height);

        ob_start();
        imagepng($thumb);
        $png = (string) ob_get_clean();

        return 'data:image/png;base64,'.base64_encode($png);
    }
}
