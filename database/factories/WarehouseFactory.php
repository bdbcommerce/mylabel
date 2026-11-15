<?php

namespace Database\Factories;

use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Warehouse>
 */
class WarehouseFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('WH-##'),
            'name' => 'Ombor '.fake()->numberBetween(1, 99),
            'address' => 'Toshkent sh., '.fake()->randomElement(['Sergeli', 'Chilonzor', 'Yashnobod']).' tumani',
            'is_active' => true,
        ];
    }
}
