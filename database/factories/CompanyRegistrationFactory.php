<?php

namespace Database\Factories;

use App\Enums\CompanyType;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyRegistration>
 */
class CompanyRegistrationFactory extends Factory
{
    /**
     * Define the model's default state: a buyer registration that created a pending company.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'company_id' => Company::factory()->pendingRegistration(),
            'full_name' => fake()->randomElement(['Aziz Karimov', 'Nodira Saidova', 'Jasur Abdullayev']),
            'tax_id' => fn (array $attributes): string => (string) Company::find($attributes['company_id'])->tax_id,
            'company_name' => null,
            'company_types' => [CompanyType::Buyer->value],
            'joined_existing_company' => false,
            // A registry match by default; unverified() for the "I checked" tick.
            'stir_lookup' => fn (array $attributes): array => ['status' => 'found', 'checked_at' => now()->toIso8601String(), 'stir' => $attributes['tax_id'], 'legal_name' => Company::find($attributes['company_id'])?->legal_name],
            'status' => RegistrationStatus::Pending,
        ];
    }

    /**
     * The STIR wasn't confirmed by the registry: not_found, failed, not_configured or not_checked (null).
     */
    public function unverified(string $status = 'not_found'): static
    {
        return $this->state(fn (array $attributes): array => ['stir_lookup' => $status === 'not_checked' ? null : ['status' => $status, 'checked_at' => now()->toIso8601String()]]);
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => RegistrationStatus::Approved, 'reviewed_at' => now()]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => RegistrationStatus::Rejected, 'reviewed_at' => now()]);
    }

    /**
     * Came through the shop's "Become a dealer" link (S5).
     */
    public function wantsDealerPrices(): static
    {
        return $this->state(fn (array $attributes): array => ['wants_dealer_prices' => true]);
    }
}
