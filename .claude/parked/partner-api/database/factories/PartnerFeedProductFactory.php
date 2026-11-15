<?php

namespace Database\Factories;

use App\Models\PartnerFeed;
use App\Models\PartnerFeedProduct;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PartnerFeedProduct>
 */
class PartnerFeedProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'partner_feed_id' => PartnerFeed::factory(),
            'product_id' => Product::factory(),
        ];
    }
}
