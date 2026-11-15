<?php

namespace Database\Factories;

use App\Models\DeliveryItem;
use App\Models\DeliveryItemSerial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryItemSerial>
 */
class DeliveryItemSerialFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $serial = strtoupper(fake()->unique()->bothify('??########'));

        return [
            'delivery_item_id' => DeliveryItem::factory(),
            'product_id' => fn (array $attributes): int => DeliveryItem::find($attributes['delivery_item_id'])->orderItem->product_id,
            'serial' => $serial,
            'serial_normalized' => DeliveryItemSerial::normalize($serial),
        ];
    }
}
