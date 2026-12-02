<?php

namespace Database\Factories;

use App\Models\KpiMonth;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiMonth>
 */
class KpiMonthFactory extends Factory
{
    /**
     * Define the model's default state: an open month (the current one).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'period' => now()->format('Y-m'),
        ];
    }

    public function closed(): static
    {
        return $this->state(fn (): array => ['closed_at' => now(), 'snapshot' => ['people' => [], 'company' => []]]);
    }
}
