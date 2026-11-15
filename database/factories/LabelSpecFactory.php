<?php

namespace Database\Factories;

use App\Enums\LabelMaterial;
use App\Models\LabelSpec;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LabelSpec>
 */
class LabelSpecFactory extends Factory
{
    /**
     * Define the model's default state: a 58×40 mm direct thermal label, one across (61 mm roll).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory()->consumable(),
            'columns' => 1,
            'width_mm' => 58,
            'height_mm' => 40,
            'material' => LabelMaterial::Thermal,
            'core_mm' => 40,
            'labels_per_roll' => 700,
            'roll_diameter_mm' => 90,
        ];
    }

    public function material(LabelMaterial $material): static
    {
        return $this->state(fn (array $attributes): array => ['material' => $material]);
    }
}
