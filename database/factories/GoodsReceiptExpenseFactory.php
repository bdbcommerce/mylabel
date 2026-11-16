<?php

namespace Database\Factories;

use App\Enums\ExpenseAllocationMethod;
use App\Enums\GoodsReceiptExpenseType;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Services\Documents\DocumentTotals;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoodsReceiptExpense>
 */
class GoodsReceiptExpenseFactory extends Factory
{
    /**
     * A freight cost from a free-text carrier, 12% VAT, split by value.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'goods_receipt_id' => GoodsReceipt::factory(),
            'type' => GoodsReceiptExpenseType::Delivery,
            'provider_name' => 'Yuk tashuvchi '.fake()->lastName(),
            'amount' => $amount = fake()->numberBetween(2, 30) * 100_000,
            'vat_rate' => 12,
            'vat_amount' => fn (array $attributes): float => DocumentTotals::line(1, $attributes['amount'], 0, $attributes['vat_rate'])['vat_amount'],
            'allocation_method' => ExpenseAllocationMethod::Value,
            'document_number' => fake()->numerify('TTN-#####'),
            'document_date' => today(),
        ];
    }

    public function customsDuty(): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => GoodsReceiptExpenseType::CustomsDuty,
            'provider_name' => 'Toshkent-Tovar bojxona posti',
            'vat_rate' => 0,
            'vat_amount' => 0,
        ]);
    }

    public function method(ExpenseAllocationMethod $method): static
    {
        return $this->state(fn (array $attributes): array => ['allocation_method' => $method]);
    }
}
