<?php

namespace Database\Factories;

use App\Enums\KpiCode;
use App\Models\KpiPlanChange;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiPlanChange>
 */
class KpiPlanChangeFactory extends Factory
{
    /**
     * Define the model's default state: a plan set before its month started.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kpi_code' => KpiCode::SalesRevenue,
            'period' => now()->addMonth()->format('Y-m'),
            'old_target' => null,
            'new_target' => fake()->numberBetween(5, 40) * 10_000_000,
            'after_start' => false,
        ];
    }
}
