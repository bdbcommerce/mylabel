<?php

namespace Database\Factories;

use App\Enums\TenderStatus;
use App\Models\Company;
use App\Models\Tender;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tender>
 */
class TenderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'title' => fake()->randomElement(['Etiketka printerlari xaridi', 'Termoetiketkalar yetkazib berish', 'Skaner va TSD xaridi']).' — '.now()->year,
            'platform' => 'xarid.uzex.uz',
            'external_ref' => fake()->numerify('########'),
            'deadline_at' => now()->addDays(fake()->numberBetween(3, 30)),
            'amount' => fake()->numberBetween(20, 300) * 1_000_000,
            'manager_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->manager_id,
            'status' => TenderStatus::Preparing,
        ];
    }

    public function status(TenderStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function submitted(): static
    {
        return $this->status(TenderStatus::Submitted);
    }

    public function won(): static
    {
        return $this->status(TenderStatus::Won);
    }

    public function lost(): static
    {
        return $this->status(TenderStatus::Lost);
    }

    public function cancelled(): static
    {
        return $this->status(TenderStatus::Cancelled);
    }
}
