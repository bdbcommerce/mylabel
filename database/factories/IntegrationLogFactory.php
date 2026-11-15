<?php

namespace Database\Factories;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Models\IntegrationLog;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<IntegrationLog>
 */
class IntegrationLogFactory extends Factory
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
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'orders.push',
            'idempotency_key' => (string) Str::ulid(),
            'status' => IntegrationLogStatus::Success,
            'attempts' => 1,
            'http_status' => 200,
            'request' => [],
            'response' => ['ok' => true],
        ];
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => IntegrationLogStatus::Failed,
            'attempts' => 3,
            'http_status' => 503,
            'response' => null,
            'error' => '1C HTTP service unavailable',
        ]);
    }
}
