<?php

namespace Database\Factories;

use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductPrice>
 */
class ProductPriceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'price_type_id' => PriceType::factory(),
            'price' => fake()->numberBetween(150, 12000) * 1000,
            'synced_at' => now(),
        ];
    }
}
