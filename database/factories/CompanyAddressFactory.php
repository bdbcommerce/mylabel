<?php

namespace Database\Factories;

use App\Enums\AddressType;
use App\Models\Company;
use App\Models\CompanyAddress;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyAddress>
 */
class CompanyAddressFactory extends Factory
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
            'type' => AddressType::Delivery,
            'address' => fake()->randomElement(['Amir Temur shoh koʻchasi', 'Bunyodkor shoh koʻchasi', 'Shota Rustaveli koʻchasi', 'Navoiy koʻchasi', 'Bobur koʻchasi', 'Mustaqillik shoh koʻchasi']).', '.fake()->numberBetween(1, 120).'-uy',
            'city' => 'Toshkent',
            'region' => fake()->randomElement(['Chilonzor tumani', 'Yunusobod tumani', 'Mirzo Ulugʻbek tumani', 'Yakkasaroy tumani', 'Mirobod tumani', 'Sergeli tumani']),
            'postal_code' => fake()->numerify('100###'),
            'contact_name' => fake()->randomElement(['Aziz', 'Dilshod', 'Jasur', 'Sardor', 'Bekzod', 'Otabek', 'Rustam', 'Nodira', 'Gulnora', 'Malika', 'Shahlo', 'Feruza']).' '.fake()->randomElement(['Karimov', 'Yusupov', 'Abdullayev', 'Xolmatov', 'Saidov', 'Rahimov', 'Tursunov', 'Ismoilov']),
            'contact_phone' => '998'.fake()->randomElement(['90', '91', '93', '94', '97', '98', '99', '33', '88']).fake()->numerify('#######'),
            'is_default' => false,
        ];
    }

    public function legal(): static
    {
        return $this->state(fn (array $attributes): array => ['type' => AddressType::Legal]);
    }

    public function asDefault(): static
    {
        return $this->state(fn (array $attributes): array => ['is_default' => true]);
    }
}
