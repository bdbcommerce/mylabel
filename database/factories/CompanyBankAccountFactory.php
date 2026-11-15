<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\CompanyBankAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyBankAccount>
 */
class CompanyBankAccountFactory extends Factory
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
            'bank_name' => fake()->randomElement(['Kapitalbank ATB', 'Hamkorbank ATB', 'Ipoteka-bank ATIB', 'Asakabank AJ', 'Orient Finans ATB']),
            'mfo' => fake()->numerify('00###'),
            'swift' => null,
            'account_number' => '20208000'.fake()->numerify('############'),
            'currency' => 'UZS',
            'is_default' => true,
        ];
    }

    public function foreign(string $currency = 'USD'): static
    {
        return $this->state(fn (array $attributes): array => [
            'bank_name' => 'Emirates NBD',
            'mfo' => null,
            'swift' => 'EBILAEAD',
            'account_number' => 'AE07'.fake()->numerify('###################'),
            'currency' => $currency,
        ]);
    }
}
