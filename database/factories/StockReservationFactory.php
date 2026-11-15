<?php

namespace Database\Factories;

use App\Enums\ReservationStatus;
use App\Models\OrderItem;
use App\Models\StockReservation;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<StockReservation>
 */
class StockReservationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reservable_type' => (new OrderItem)->getMorphClass(),
            'reservable_id' => fn (): string => (string) OrderItem::factory()->create()->id,
            'product_id' => fn (array $attributes): int => OrderItem::find($attributes['reservable_id'])->product_id,
            'warehouse_id' => Warehouse::factory(),
            'qty' => fake()->numberBetween(1, 5),
            'status' => ReservationStatus::Active,
        ];
    }

    /**
     * Reserve stock for a given order line or service-ticket part.
     */
    public function reserving(Model $reservable): static
    {
        return $this->state(fn (array $attributes): array => [
            'reservable_type' => $reservable->getMorphClass(),
            'reservable_id' => (string) $reservable->getKey(),
            'product_id' => $reservable->product_id,
        ]);
    }

    public function released(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => ReservationStatus::Released]);
    }

    public function consumed(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => ReservationStatus::Consumed]);
    }
}
