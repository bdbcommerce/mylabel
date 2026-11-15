<?php

namespace Database\Factories;

use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PriceAgreementItem>
 */
class PriceAgreementItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'price_agreement_id' => PriceAgreement::factory(),
            'line_no' => 1,
            'product_id' => Product::factory(),
            'price' => fn (array $attributes): float => round((float) Product::find($attributes['product_id'])->base_price * 0.9, 2),
        ];
    }
}
