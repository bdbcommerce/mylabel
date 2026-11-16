<?php

namespace Database\Factories;

use App\Enums\EquipmentCondition;
use App\Enums\EquipmentStatus;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Equipment>
 */
class EquipmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory()->equipment(),
            'serial_number' => strtoupper(fake()->unique()->bothify('??#?######')),
            'serial_normalized' => fn (array $attributes): string => Equipment::normalizeSerial($attributes['serial_number']),
            'condition' => EquipmentCondition::New,
            'status' => EquipmentStatus::InStock,
            'supplier_warranty_until' => now()->addYear(),
        ];
    }

    public function soldTo(Company $company): static
    {
        return $this->state(fn (array $attributes): array => [
            'company_id' => $company->id,
            'status' => EquipmentStatus::Sold,
            'sold_at' => now()->subMonth(),
            'warranty_until' => now()->subMonth()->addYear(),
        ]);
    }

    /**
     * A client's own unit not bought from us: no product link, just a model description.
     */
    public function clientOwned(Company $company): static
    {
        return $this->state(fn (array $attributes): array => [
            'product_id' => null,
            'model_text' => 'Canon LBP2900',
            'company_id' => $company->id,
            'status' => EquipmentStatus::ClientOwned,
            'supplier_warranty_until' => null,
        ]);
    }

    public function used(): static
    {
        return $this->state(fn (array $attributes): array => ['condition' => EquipmentCondition::Used]);
    }

    public function refurbished(): static
    {
        return $this->state(fn (array $attributes): array => ['condition' => EquipmentCondition::Refurbished]);
    }
}
