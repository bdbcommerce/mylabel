<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Offer;
use App\Models\Order;
use App\Models\SalesContract;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('order'),
            'status' => OrderStatus::New,
            'company_id' => Company::factory(),
            'manager_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->manager_id,
            'offer_id' => null,
            'language' => 'uz',
            'currency' => 'UZS',
        ];
    }

    /**
     * With a per-order sales contract issued to the order's client.
     */
    public function withContract(): static
    {
        return $this->state(fn (array $attributes): array => [
            'sales_contract_id' => fn (array $attributes): int => SalesContract::factory()->create(['company_id' => $attributes['company_id']])->id,
        ]);
    }

    public function status(OrderStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function accepted(): static
    {
        return $this->status(OrderStatus::Accepted);
    }

    public function delivered(): static
    {
        return $this->status(OrderStatus::Delivered);
    }

    public function cancelled(): static
    {
        return $this->status(OrderStatus::Cancelled);
    }

    public function fromOffer(Offer $offer): static
    {
        return $this->state(fn (array $attributes): array => [
            'offer_id' => $offer->id,
            'company_id' => $offer->company_id,
            'manager_id' => $offer->manager_id,
            'contact_user_id' => $offer->contact_user_id,
        ]);
    }
}
