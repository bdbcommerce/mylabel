<?php

namespace Database\Factories;

use App\Enums\PaperType;
use App\Models\Product;
use App\Models\ReceiptRollSpec;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReceiptRollSpec>
 */
class ReceiptRollSpecFactory extends Factory
{
    /**
     * Define the model's default state: thermal 80 mm × 80 m on a 12 mm core.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory()->consumable(),
            'paper_width_mm' => 80,
            'core_mm' => 12,
            'length_m' => 80,
            'outer_diameter_mm' => null,
            'paper_type' => PaperType::Thermal,
        ];
    }

    public function coreless(): static
    {
        return $this->state(['core_mm' => null]);
    }
}
