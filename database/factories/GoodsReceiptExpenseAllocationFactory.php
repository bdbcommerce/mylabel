<?php

namespace Database\Factories;

use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptExpenseAllocation;
use App\Models\GoodsReceiptItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoodsReceiptExpenseAllocation>
 */
class GoodsReceiptExpenseAllocationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'goods_receipt_expense_id' => GoodsReceiptExpense::factory(),
            'goods_receipt_item_id' => fn (array $attributes): int => GoodsReceiptItem::factory()->create(['goods_receipt_id' => GoodsReceiptExpense::find($attributes['goods_receipt_expense_id'])->goods_receipt_id])->id,
            'basis' => 1,
            'amount' => fn (array $attributes): float => (float) GoodsReceiptExpense::find($attributes['goods_receipt_expense_id'])->amount,
            'net_amount' => fn (array $attributes): float => GoodsReceiptExpense::find($attributes['goods_receipt_expense_id'])->netAmount(),
        ];
    }
}
