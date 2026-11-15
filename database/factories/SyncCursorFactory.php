<?php

namespace Database\Factories;

use App\Enums\IntegrationSystem;
use App\Models\SyncCursor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SyncCursor>
 */
class SyncCursorFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'system' => IntegrationSystem::OneC,
            'entity' => fake()->unique()->randomElement(['products', 'prices', 'stock', 'companies', 'payments']),
            'cursor' => now()->toIso8601String(),
            'last_synced_at' => now(),
        ];
    }
}
