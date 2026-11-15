<?php

namespace App\Services\Products\Drawings;

use App\Enums\DrawingView;
use App\Models\Product;
use App\Models\ProductImage;

/**
 * Alt text of the auto-drawn images per page language (S11b spec §9), built at render time from the saved spec (not
 * stored): numbers in the language's format (uz/ru comma, en dot), "×" between sizes, "taxminan / примерно / about"
 * before a calculated diameter. Uploaded photos keep their stored alt (else the product name).
 */
class DrawingAlt
{
    public function __construct(private readonly ProductDrawings $drawings) {}

    public function for(ProductImage $image, Product $product, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        if (! $image->isAuto() || $image->view === null) {
            return filled($image->alt) ? (string) $image->alt : $product->name;
        }

        $inputs = $this->drawings->inputsFor($product);

        if ($inputs === null) {
            return $product->name;
        }

        if ($image->view === DrawingView::Roll) {
            return __('shop.drawing.roll', ['name' => $product->name], $locale);
        }

        $p = $inputs->params;
        $number = fn (float|int|null $value): string => self::number((float) $value, $locale);
        $diameter = [
            'd' => $number($inputs->diameter()),
            'approx' => $inputs->isDiameterExact() ? '' : __('shop.drawing.approx', [], $locale),
        ];
        $front = $image->view === DrawingView::Front;

        return match ($inputs->type) {
            DrawingInputs::LABEL => $front
                ? __('shop.drawing.label_front', [
                    'name' => $product->name,
                    'w' => $number((float) $product->labelSpec?->width_mm),
                    'h' => $number($p['height_mm']),
                    'n' => $p['columns'],
                    'roll' => $number($p['roll_width_mm']),
                    'liner' => __("shop.drawing.liner.{$p['liner_colour']}", [], $locale),
                ], $locale)
                : __('shop.drawing.label_side', ['name' => $product->name, 'core' => $number($p['core_mm']), ...$diameter], $locale),
            DrawingInputs::RIBBON => $front
                ? __('shop.drawing.ribbon_front', [
                    'name' => $product->name,
                    'w' => $number($p['width_mm']),
                    'colour' => __("shop.drawing.colour.{$p['colour']}", [], $locale),
                    'notch' => __("shop.drawing.notch.{$p['core_notch']}", [], $locale),
                ], $locale)
                : __('shop.drawing.ribbon_side', [
                    'name' => $product->name,
                    'core' => $number($p['core_mm']),
                    'ink' => __('shop.drawing.ink.'.($p['winding'] === 'in' ? 'in' : 'out'), [], $locale),
                    ...$diameter,
                ], $locale),
            default => $front
                ? __('shop.drawing.receipt_front', ['name' => $product->name, 'w' => $number($p['paper_width_mm'])], $locale)
                : __('shop.drawing.receipt_side', [
                    'name' => $product->name,
                    'core' => $p['core_mm'] === null
                        ? __('shop.drawing.coreless', [], $locale)
                        : __('shop.drawing.core', ['d' => $number($p['core_mm'])], $locale),
                    ...$diameter,
                ], $locale),
        };
    }

    /**
     * Whether the product's drawings show a calculated (approximate) diameter, for the gallery caption.
     */
    public function hasApproximateDiameter(Product $product): bool
    {
        $inputs = $this->drawings->inputsFor($product);

        return $inputs !== null && $inputs->diameter() !== null && ! $inputs->isDiameterExact();
    }

    /**
     * Up to one decimal, trailing zero dropped; a decimal dot in en, a comma in uz/ru.
     */
    public static function number(float $value, string $locale): string
    {
        $text = rtrim(rtrim(number_format(round($value, 1), 1, '.', ''), '0'), '.');

        return $locale === 'en' ? $text : str_replace('.', ',', $text);
    }
}
