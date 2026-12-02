<?php

namespace Database\Factories;

use App\Enums\KpiCode;
use App\Models\KpiPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiPlan>
 */
class KpiPlanFactory extends Factory
{
    /**
     * Define the model's default state: a sales revenue plan for a person, this month.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kpi_code' => KpiCode::SalesRevenue,
            'period' => now()->format('Y-m'),
            'target' => fake()->numberBetween(5, 40) * 10_000_000,
        ];
    }

    public function company(): static
    {
        return $this->state(fn (): array => ['user_id' => null, 'kpi_code' => KpiCode::CompanyRevenue]);
    }
}
