<?php

namespace Database\Factories;

use App\Enums\InvestmentContributionSource;
use App\Enums\PaymentStatus;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentContribution;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentContribution>
 */
class InvestmentContributionFactory extends Factory
{
    /**
     * A contribution from a confirmed incoming payment of the agreement's investor, linked to it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'investment_agreement_id' => InvestmentAgreement::factory()->active(),
            'payment_id' => fn (array $attributes): string => Payment::factory()->create([
                'status' => PaymentStatus::Confirmed,
                'company_id' => InvestmentAgreement::find($attributes['investment_agreement_id'])->company_id,
                'investment_agreement_id' => $attributes['investment_agreement_id'],
                'auto_matched_at' => now(),
                'amount' => 300_000_000,
                'unallocated_amount' => 300_000_000,
            ])->id,
            'source' => InvestmentContributionSource::Payment,
            'amount' => fn (array $attributes): float => (float) Payment::find($attributes['payment_id'])->amount,
            'received_on' => now()->toDateString(),
        ];
    }

    public function rollover(): static
    {
        return $this->state(fn (array $attributes): array => [
            'payment_id' => null,
            'source' => InvestmentContributionSource::Rollover,
            'amount' => 150_000_000,
        ]);
    }
}
