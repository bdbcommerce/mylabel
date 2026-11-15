<?php

namespace Database\Factories;

use App\Enums\ContractType;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\SalesContract;
use App\Services\Documents\ContractNumberFormat;
use App\Services\Documents\SalesContracts;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Numbers come from the real yearly counter (DocumentSequence 'sales_contract'), so factory contracts and contracts
 * issued by orders never collide.
 *
 * @extends Factory<SalesContract>
 */
class SalesContractFactory extends Factory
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
            'type' => ContractType::PerOrder,
            'year' => now()->year,
            'seq' => fn (array $attributes): int => DocumentSequence::nextValue(SalesContracts::SEQUENCE, now()->setDate((int) $attributes['year'], 6, 1)),
            'number' => fn (array $attributes): string => ContractNumberFormat::format(ContractNumberFormat::DEFAULT, (int) $attributes['seq'], (int) $attributes['year']),
            'contract_date' => fn (array $attributes): string => now()->year === (int) $attributes['year'] ? today()->toDateString() : $attributes['year'].'-01-15',
        ];
    }

    public function annual(?int $year = null): static
    {
        return $this->state(fn (array $attributes): array => array_filter(['type' => ContractType::Annual, 'year' => $year]));
    }

    public function forCompany(Company $company): static
    {
        return $this->state(fn (array $attributes): array => ['company_id' => $company->id]);
    }
}
