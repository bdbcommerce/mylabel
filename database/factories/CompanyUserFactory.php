<?php

namespace Database\Factories;

use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyUser>
 */
class CompanyUserFactory extends Factory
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
            'user_id' => User::factory(),
            'contact_role' => fake()->randomElement(ContactRole::cases()),
            'position' => fake()->randomElement(['Direktor', 'Taʼminot boʻyicha menejer', 'Bosh hisobchi', 'IT mutaxassisi']),
            'is_primary' => false,
            'can_order' => true,
        ];
    }

    public function primary(): static
    {
        return $this->state(fn (array $attributes): array => ['is_primary' => true]);
    }

    /**
     * A contact registered through the Telegram Mini App, waiting for approval.
     */
    public function pending(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => ContactStatus::Pending]);
    }
}
