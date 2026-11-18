<?php

namespace Database\Factories;

use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentPrincipalTerms;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\InvestmentAgreement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentAgreement>
 */
class InvestmentAgreementFactory extends Factory
{
    /**
     * A draft for an investor-only company, this calendar year, 50% after tax.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('investment_agreement'),
            'status' => InvestmentAgreementStatus::Draft,
            'company_id' => Company::factory()->investorOnly(),
            'language' => 'uz',
            'committed_amount' => fake()->numberBetween(1, 20) * 100_000_000,
            'currency' => 'UZS',
            'profit_share_pct' => 50,
            'profit_basis' => 'after_tax',
            'starts_on' => now()->startOfYear()->toDateString(),
            'ends_on' => now()->endOfYear()->toDateString(),
            'principal_terms' => InvestmentPrincipalTerms::ReturnAtEnd,
            'paper_number' => fake()->numerify('INV-AG-####'),
            'signed_on' => now()->startOfYear()->subDays(3)->toDateString(),
        ];
    }

    public function status(InvestmentAgreementStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    /**
     * Waiting for activation: a draft with the submit flag.
     */
    public function submitted(): static
    {
        return $this->state(fn (array $attributes): array => ['submitted_at' => now()]);
    }

    public function active(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => InvestmentAgreementStatus::Active,
            'submitted_at' => now()->subDays(2),
            'activated_at' => now()->subDay(),
        ]);
    }

    public function ended(): static
    {
        return $this->active()->state(fn (array $attributes): array => [
            'status' => InvestmentAgreementStatus::Ended,
            'ended_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => InvestmentAgreementStatus::Cancelled,
            'cancelled_at' => now(),
            'cancel_reason' => 'Investor withdrew before signing',
        ]);
    }

    /**
     * The renewal of $source: same investor, from the day after it ends, in its chain.
     */
    public function renewalOf(InvestmentAgreement $source): static
    {
        return $this->state(fn (array $attributes): array => [
            'company_id' => $source->company_id,
            'starts_on' => $source->ends_on?->copy()->addDay()->toDateString(),
            'ends_on' => $source->ends_on?->copy()->addYear()->toDateString(),
            'renewed_from_id' => $source->id,
            'chain_root_id' => $source->chainRootId(),
            'paper_number' => null,
            'signed_on' => null,
        ]);
    }
}
