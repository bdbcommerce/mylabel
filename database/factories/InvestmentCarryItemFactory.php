<?php

namespace Database\Factories;

use App\Enums\InvestmentCarryKind;
use App\Enums\InvestmentCarryStatus;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentCarryItem>
 */
class InvestmentCarryItemFactory extends Factory
{
    /**
     * Five unsold funded units still in the source agreement's run-off.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => InvestmentCarryKind::Unsold,
            'status' => InvestmentCarryStatus::Open,
            'from_agreement_id' => InvestmentAgreement::factory()->ended(),
            'chain_root_id' => fn (array $attributes): string => InvestmentAgreement::find($attributes['from_agreement_id'])->chainRootId(),
            'product_id' => Product::factory(),
            'received_at' => now()->subMonths(4),
            'qty' => 5,
            'landed_unit_cost' => 1_200_000,
            'cost_total' => 6_000_000,
            'funded_fraction' => 0.75,
        ];
    }

    public function pendingSale(): static
    {
        return $this->state(fn (array $attributes): array => ['kind' => InvestmentCarryKind::PendingSale, 'revenue_net' => 7_500_000]);
    }
}
