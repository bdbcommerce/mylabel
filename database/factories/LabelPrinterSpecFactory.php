<?php

namespace Database\Factories;

use App\Enums\PrintMethod;
use App\Models\LabelPrinterSpec;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LabelPrinterSpec>
 */
class LabelPrinterSpecFactory extends Factory
{
    /**
     * Define the model's default state: a 4-inch thermal transfer desktop printer (Zebra ZD421t class).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory()->equipment(),
            'print_method' => PrintMethod::ThermalTransfer,
            'dpi' => 203,
            'max_print_width_mm' => 104,
            'max_media_width_mm' => 118,
            'accepted_core_mm' => [25, 40],
            'max_roll_diameter_mm' => 127,
            'ribbon_max_width_mm' => 110,
            'ribbon_max_length_m' => 300,
            'ribbon_core_mm' => 12.7,
            'ribbon_windings' => ['out'],
        ];
    }

    /**
     * A direct thermal printer: no ribbon.
     */
    public function directThermal(): static
    {
        return $this->state(fn (array $attributes): array => [
            'print_method' => PrintMethod::DirectThermal,
            'ribbon_max_width_mm' => null,
            'ribbon_max_length_m' => null,
            'ribbon_core_mm' => null,
            'ribbon_windings' => null,
        ]);
    }
}
