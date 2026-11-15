<?php

namespace Database\Factories;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoodsReceiptItem>
 */
class GoodsReceiptItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'goods_receipt_id' => GoodsReceipt::factory(),
            'line_no' => 1,
            'purchase_order_item_id' => fn (array $attributes): int => PurchaseOrderItem::factory()->create(['purchase_order_id' => GoodsReceipt::find($attributes['goods_receipt_id'])->purchase_order_id])->id,
            'product_id' => fn (array $attributes): int => PurchaseOrderItem::find($attributes['purchase_order_item_id'])->product_id,
            'is_substitution' => false,
            'qty_received' => fn (array $attributes): float => (float) PurchaseOrderItem::find($attributes['purchase_order_item_id'])->qty,
            'qty_rejected' => 0,
        ];
    }
}
