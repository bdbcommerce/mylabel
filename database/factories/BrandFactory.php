<?php

namespace Database\Factories;

use App\Models\Brand;
use App\Services\Shop\Slug;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Brand>
 */
class BrandFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $name = ucfirst(fake()->unique()->word()),
            'slug' => Slug::from($name),
        ];
    }
}
