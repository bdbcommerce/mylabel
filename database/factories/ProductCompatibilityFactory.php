<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductCompatibility;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductCompatibility>
 */
class ProductCompatibilityFactory extends Factory
{
    /**
     * Define the model's default state: a spare part that fits a device we sell.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory()->sparePart(),
            'compatible_product_id' => Product::factory()->equipment(),
            'model_name' => null,
        ];
    }

    /**
     * Fits a model we don't sell, by name.
     */
    public function unsoldModel(string $name = 'Zebra ZD420t'): static
    {
        return $this->state(fn (array $attributes): array => ['compatible_product_id' => null, 'model_name' => $name]);
    }
}
