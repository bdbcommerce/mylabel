<?php

namespace Database\Factories;

use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentPayoutType;
use App\Models\DocumentSequence;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentPayout;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentPayout>
 */
class InvestmentPayoutFactory extends Factory
{
    /**
     * A requested profit-share payout of an ended agreement, no withholding.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('investment_payout'),
            'status' => InvestmentPayoutStatus::Requested,
            'type' => InvestmentPayoutType::ProfitShare,
            'investment_agreement_id' => InvestmentAgreement::factory()->ended(),
            'company_id' => fn (array $attributes): int => InvestmentAgreement::find($attributes['investment_agreement_id'])->company_id,
            'amount' => 12_000_000,
            'tax_withheld' => 0,
            'net_amount' => 12_000_000,
            'currency' => 'UZS',
        ];
    }
}
