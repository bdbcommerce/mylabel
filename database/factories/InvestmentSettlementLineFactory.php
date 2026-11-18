<?php

namespace Database\Factories;

use App\Enums\InvestmentSettlementLineKind;
use App\Models\InvestmentSettlement;
use App\Models\InvestmentSettlementLine;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentSettlementLine>
 */
class InvestmentSettlementLineFactory extends Factory
{
    /**
     * A recognised sale of 10 units.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'investment_settlement_id' => InvestmentSettlement::factory(),
            'kind' => InvestmentSettlementLineKind::Sale,
            'product_id' => Product::factory(),
            'qty' => 10,
            'landed_unit_cost' => 900_000,
            'cost_total' => 9_000_000,
            'revenue_net' => 12_000_000,
            'funded_fraction' => 0.8,
            'paid_on' => now()->subDays(5)->toDateString(),
        ];
    }
}
