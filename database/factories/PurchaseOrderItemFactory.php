<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\Documents\DocumentTotals;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseOrderItem>
 */
class PurchaseOrderItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'purchase_order_id' => PurchaseOrder::factory(),
            'line_no' => 1,
            'product_id' => Product::factory(),
            'sku' => fn (array $attributes): ?string => Product::find($attributes['product_id'])?->sku,
            'name' => fn (array $attributes): string => Product::find($attributes['product_id'])?->name ?? fake()->words(3, true),
            'unit' => 'pcs',
            'qty' => fake()->numberBetween(1, 10),
            'unit_price' => fn (array $attributes): float => (float) (Product::find($attributes['product_id'])?->base_price ?? fake()->numberBetween(100, 5000) * 1000),
            'discount_pct' => 0,
            'vat_rate' => 12,
            'line_total' => fn (array $attributes): float => DocumentTotals::line($attributes['qty'], $attributes['unit_price'], $attributes['discount_pct'], $attributes['vat_rate'])['line_total'],
            'vat_amount' => fn (array $attributes): float => DocumentTotals::line($attributes['qty'], $attributes['unit_price'], $attributes['discount_pct'], $attributes['vat_rate'])['vat_amount'],
            'order_item_id' => null,
        ];
    }
}
