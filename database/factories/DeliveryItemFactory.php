<?php

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryItem>
 */
class DeliveryItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'delivery_id' => Delivery::factory(),
            'line_no' => 1,
            'order_item_id' => fn (array $attributes): int => OrderItem::factory()->create(['order_id' => Delivery::find($attributes['delivery_id'])->order_id])->id,
            'qty' => fn (array $attributes): float => (float) OrderItem::find($attributes['order_item_id'])->qty,
            'qty_accepted' => null,
        ];
    }
}
