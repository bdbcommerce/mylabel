<?php

namespace Database\Factories;

use App\Enums\PriceAgreementStatus;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\PriceAgreement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PriceAgreement>
 */
class PriceAgreementFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('price_agreement'),
            'status' => PriceAgreementStatus::Draft,
            'company_id' => Company::factory(),
            'manager_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->manager_id,
            'valid_from' => now()->startOfYear(),
            'valid_to' => now()->endOfYear(),
            'currency' => 'UZS',
        ];
    }

    public function status(PriceAgreementStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function active(): static
    {
        return $this->status(PriceAgreementStatus::Active);
    }

    public function expired(): static
    {
        return $this->status(PriceAgreementStatus::Expired);
    }

    public function cancelled(): static
    {
        return $this->status(PriceAgreementStatus::Cancelled);
    }
}
