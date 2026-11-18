<?php

namespace Database\Factories;

use App\Enums\InvestmentWriteoffReason;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentCarryWriteoff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentCarryWriteoff>
 */
class InvestmentCarryWriteoffFactory extends Factory
{
    /**
     * A proposed dead-stock write-off waiting for the admin.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'investment_carry_item_id' => InvestmentCarryItem::factory(),
            'reason' => InvestmentWriteoffReason::DeadStock,
            'proposed_at' => now(),
        ];
    }
}
