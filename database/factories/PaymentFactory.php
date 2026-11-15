<?php

namespace Database\Factories;

use App\Enums\PaymentDirection;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('payment'),
            'status' => PaymentStatus::Pending,
            'company_id' => Company::factory(),
            'manager_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->manager_id,
            'direction' => PaymentDirection::Incoming,
            'method' => PaymentMethod::Bank,
            'amount' => fake()->numberBetween(1, 50) * 1_000_000,
            'currency' => 'UZS',
            'exchange_rate' => 1,
            'paid_at' => now(),
            'reference' => fake()->numerify('TT-######'),
        ];
    }

    public function status(PaymentStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function confirmed(): static
    {
        return $this->status(PaymentStatus::Confirmed);
    }

    public function cancelled(): static
    {
        return $this->status(PaymentStatus::Cancelled);
    }

    public function outgoing(): static
    {
        return $this->state(fn (array $attributes): array => ['direction' => PaymentDirection::Outgoing, 'manager_id' => null]);
    }
}
