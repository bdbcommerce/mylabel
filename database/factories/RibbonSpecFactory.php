<?php

namespace Database\Factories;

use App\Enums\RibbonType;
use App\Enums\RibbonWinding;
use App\Models\Product;
use App\Models\RibbonSpec;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RibbonSpec>
 */
class RibbonSpecFactory extends Factory
{
    /**
     * Define the model's default state: wax 110 mm × 300 m, OUT, 12.7 mm core.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory()->consumable(),
            'type' => RibbonType::Wax,
            'width_mm' => 110,
            'length_m' => 300,
            'core_mm' => 12.7,
            'winding' => RibbonWinding::Out,
        ];
    }
}
