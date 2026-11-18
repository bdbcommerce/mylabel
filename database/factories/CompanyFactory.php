<?php

namespace Database\Factories;

use App\Enums\CompanyStatus;
use App\Enums\ContractType;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\PriceType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'legal_name' => fake()->randomElement(['Toshkent Ofis Servis', 'Yunusobod Biznes Markazi', 'Chilonzor Print', 'Mirobod Logistika', 'Sergeli Qurilish Invest', 'Navoiy Savdo', 'Shayxontohur Texnika']).' '.fake()->randomElement(['MChJ', 'AJ', 'XK']),
            'short_name' => null,
            'tax_id' => fake()->unique()->numerify('3########'),
            'is_client' => true,
            'is_supplier' => false,
            'price_type_id' => PriceType::factory(),
            'payment_terms_days' => fake()->randomElement([null, 7, 14, 30]),
            'contract_type' => ContractType::Annual,
            'status' => CompanyStatus::Active,
            'email' => fake()->unique()->safeEmail(),
            'phone' => '998'.fake()->randomElement(['90', '91', '93', '94', '97', '98', '99', '33', '88']).fake()->numerify('#######'),
        ];
    }

    public function client(): static
    {
        return $this->state(fn (array $attributes): array => ['is_client' => true, 'is_supplier' => false]);
    }

    public function supplier(): static
    {
        return $this->state(fn (array $attributes): array => ['is_client' => false, 'is_supplier' => true]);
    }

    public function clientAndSupplier(): static
    {
        return $this->state(fn (array $attributes): array => ['is_client' => true, 'is_supplier' => true]);
    }

    /**
     * An investor (S12b G1); combine with client() / supplier() for a company that is both.
     */
    public function investor(): static
    {
        return $this->state(fn (array $attributes): array => ['is_investor' => true]);
    }

    /**
     * An investor that is nothing else (e.g. an individual with a 14-digit PINFL).
     */
    public function investorOnly(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_investor' => true, 'is_client' => false, 'is_supplier' => false, 'manager_id' => null,
            'tax_id' => fake()->numerify('3#############'), 'contract_type' => null, 'price_type_id' => null,
        ]);
    }

    public function blocked(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => CompanyStatus::Blocked]);
    }

    public function perOrderContract(): static
    {
        return $this->state(fn (array $attributes): array => ['contract_type' => ContractType::PerOrder]);
    }

    /**
     * A card not set up yet (e.g. imported from 1C): its first order asks for the contract type.
     */
    public function withoutContractType(): static
    {
        return $this->state(fn (array $attributes): array => ['contract_type' => null]);
    }

    /**
     * Created by a Telegram Mini App registration and not reviewed yet.
     */
    public function pendingRegistration(): static
    {
        return $this->state(fn (array $attributes): array => [
            'registration_status' => RegistrationStatus::Pending,
            'manager_id' => null,
            'contract_type' => null,
            'price_type_id' => null,
        ]);
    }

    public function transport(): static
    {
        return $this->state(fn (array $attributes): array => ['is_client' => false, 'is_supplier' => false, 'is_transport' => true]);
    }

    public function managedBy(User $manager): static
    {
        return $this->state(fn (array $attributes): array => ['manager_id' => $manager->id]);
    }
}
