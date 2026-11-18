<?php

namespace Database\Factories;

use App\Enums\InvestmentSettlementKind;
use App\Enums\InvestmentSettlementStatus;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentSettlement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentSettlement>
 */
class InvestmentSettlementFactory extends Factory
{
    /**
     * A draft period settlement of an ended agreement with a small estimate.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'investment_agreement_id' => InvestmentAgreement::factory()->ended(),
            'chain_root_id' => fn (array $attributes): string => InvestmentAgreement::find($attributes['investment_agreement_id'])->chainRootId(),
            'kind' => InvestmentSettlementKind::Period,
            'status' => InvestmentSettlementStatus::Draft,
            'period_from' => fn (array $attributes): string => InvestmentAgreement::find($attributes['investment_agreement_id'])->starts_on->toDateString(),
            'cut_off_on' => fn (array $attributes): string => InvestmentAgreement::find($attributes['investment_agreement_id'])->ends_on->toDateString(),
            'revenue_net' => 120_000_000,
            'cost_of_sales' => 90_000_000,
            'gross_margin' => 30_000_000,
            'pool_landed_cost' => 100_000_000,
            'contributions_total' => 80_000_000,
            'funded_fraction' => 0.8,
            'profit_share_pct' => 50,
        ];
    }

    public function runOff(): static
    {
        return $this->state(fn (array $attributes): array => ['kind' => InvestmentSettlementKind::RunOff]);
    }
}
