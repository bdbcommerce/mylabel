<?php

namespace Database\Factories;

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryShortReason;
use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\DocumentSequence;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Delivery>
 */
class DeliveryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('delivery'),
            'status' => DeliveryStatus::Pending,
            'order_id' => Order::factory()->accepted(),
            'company_id' => fn (array $attributes): int => Order::find($attributes['order_id'])->company_id,
            'manager_id' => fn (array $attributes): ?int => Order::find($attributes['order_id'])->manager_id,
            'method' => DeliveryMethod::Courier,
            'address_text' => fn (): string => fake()->streetAddress().', Toshkent',
            'address_region' => 'tashkent_city',
            'contact_name' => fn (): string => fake()->name(),
            'contact_phone' => fn (): string => '998'.fake()->numerify('9#######'),
            'planned_at' => now()->addDay(),
        ];
    }

    public function status(DeliveryStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function pending(): static
    {
        return $this->status(DeliveryStatus::Pending);
    }

    /**
     * Completed with a short line (the lines' qty_accepted is the caller's: delivery items are separate).
     */
    public function partial(): static
    {
        return $this->completedState(DeliveryStatus::Partial)->state(fn (array $attributes): array => [
            'partial_reason_code' => DeliveryShortReason::Damaged,
            'partial_reason_text' => 'Bitta quti shikastlangan.',
        ]);
    }

    public function delivered(): static
    {
        return $this->completedState(DeliveryStatus::Delivered);
    }

    public function cancelled(): static
    {
        return $this->status(DeliveryStatus::Cancelled)->state(fn (array $attributes): array => ['cancelled_at' => now()]);
    }

    public function courier(): static
    {
        return $this->state(fn (array $attributes): array => ['method' => DeliveryMethod::Courier]);
    }

    /**
     * Picked up by the client: no address, no courier.
     */
    public function pickup(): static
    {
        return $this->state(fn (array $attributes): array => [
            'method' => DeliveryMethod::Pickup,
            'assigned_user_id' => null,
            'address_id' => null,
            'address_text' => null,
            'address_region' => null,
            'contact_name' => null,
            'contact_phone' => null,
        ]);
    }

    public function transportCompany(): static
    {
        return $this->state(fn (array $attributes): array => [
            'method' => DeliveryMethod::TransportCompany,
            'carrier_name' => 'Fargo Express',
            'tracking_no' => fake()->numerify('FG########'),
        ]);
    }

    private function completedState(DeliveryStatus $status): static
    {
        return $this->status($status)->state(fn (array $attributes): array => [
            'delivered_at' => now(),
            'recipient_name' => fake()->name(),
        ]);
    }
}
