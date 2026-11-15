<?php

namespace Database\Factories;

use App\Models\PriceType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PriceType>
 */
class PriceTypeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->lexify('type-????'),
            'name' => fake()->randomElement(['Chakana', 'Ulgurji', 'Diler']),
            'is_default' => false,
        ];
    }
}
