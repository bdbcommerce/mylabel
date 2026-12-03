<?php

namespace Database\Factories;

use App\Enums\PriceSource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\Documents\DocumentTotals;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'line_no' => 1,
            'product_id' => Product::factory(),
            'sku' => fn (array $attributes): ?string => Product::find($attributes['product_id'])?->sku,
            'name' => fn (array $attributes): string => Product::find($attributes['product_id'])?->name ?? fake()->words(3, true),
            'unit' => 'pcs',
            'qty' => fake()->numberBetween(1, 10),
            'unit_price' => fn (array $attributes): float => (float) (Product::find($attributes['product_id'])?->base_price ?? fake()->numberBetween(100, 5000) * 1000),
            // Factory lines are priced automatically: the list price is the price (S15a-2).
            'list_unit_price' => fn (array $attributes): float => (float) $attributes['unit_price'],
            'discount_pct' => 0,
            'vat_rate' => 12,
            'line_total' => fn (array $attributes): float => DocumentTotals::line($attributes['qty'], $attributes['unit_price'], $attributes['discount_pct'], $attributes['vat_rate'])['line_total'],
            'vat_amount' => fn (array $attributes): float => DocumentTotals::line($attributes['qty'], $attributes['unit_price'], $attributes['discount_pct'], $attributes['vat_rate'])['vat_amount'],
            'price_source' => PriceSource::Base,
            'is_backorder' => false,
        ];
    }

    public function backorder(): static
    {
        return $this->state(fn (array $attributes): array => ['is_backorder' => true]);
    }
}
