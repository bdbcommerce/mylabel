<?php

namespace Database\Factories;

use App\Enums\DrawingView;
use App\Enums\ImageSource;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductImage>
 */
class ProductImageFactory extends Factory
{
    /**
     * Define the model's default state: a photo that isn't the main one.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'path' => 'products/'.fake()->uuid().'.jpg',
            'sort_order' => 0,
            'is_main' => false,
            'alt' => null,
        ];
    }

    public function main(): static
    {
        return $this->state(fn (array $attributes): array => ['is_main' => true]);
    }

    /**
     * An auto-drawn view (S11b): SVG in path, PNG in raster_path, sorted after uploads.
     */
    public function auto(DrawingView $view = DrawingView::Front): static
    {
        return $this->state(fn (array $attributes): array => [
            'source' => ImageSource::Auto,
            'view' => $view,
            'path' => "products/auto/{$view->value}-".fake()->regexify('[0-9a-f]{12}').'.svg',
            'raster_path' => "products/auto/{$view->value}-".fake()->regexify('[0-9a-f]{12}').'.png',
            'sort_order' => $view->position(),
            'alt' => null,
        ]);
    }
}
