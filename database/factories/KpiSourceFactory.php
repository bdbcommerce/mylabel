<?php

namespace Database\Factories;

use App\Enums\KpiCode;
use App\Models\KpiSource;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiSource>
 */
class KpiSourceFactory extends Factory
{
    /**
     * Define the model's default state: an order source with nothing counted yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_type' => (new Order)->getMorphClass(),
            'source_id' => fn (): string => Order::factory()->create()->id,
            'kpi_code' => KpiCode::SalesRevenue,
            'company_id' => fn (array $attributes): ?int => Order::find($attributes['source_id'])?->company_id,
            'counted_amount' => 0,
            'counted_net' => 0,
        ];
    }
}
