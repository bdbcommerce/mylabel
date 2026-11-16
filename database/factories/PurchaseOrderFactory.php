<?php

namespace Database\Factories;

use App\Enums\PurchaseOrderStatus;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseOrder>
 */
class PurchaseOrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('purchase_order'),
            'status' => PurchaseOrderStatus::Draft,
            'company_id' => Company::factory()->supplier(),
            'currency' => 'UZS',
            // UZS: no rate (S12 C1).
            'exchange_rate' => null,
            'language' => 'uz',
            'expected_at' => now()->addWeek(),
        ];
    }

    public function status(PurchaseOrderStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function pendingApproval(): static
    {
        return $this->status(PurchaseOrderStatus::PendingApproval);
    }

    public function approved(): static
    {
        return $this->status(PurchaseOrderStatus::Approved);
    }

    public function sent(): static
    {
        return $this->status(PurchaseOrderStatus::Sent);
    }

    public function partiallyReceived(): static
    {
        return $this->status(PurchaseOrderStatus::PartiallyReceived);
    }

    public function received(): static
    {
        return $this->status(PurchaseOrderStatus::Received);
    }

    public function closed(): static
    {
        return $this->status(PurchaseOrderStatus::Closed);
    }

    public function cancelled(): static
    {
        return $this->status(PurchaseOrderStatus::Cancelled);
    }

    /**
     * An import PO in a foreign currency, with its own rate to UZS on its own rate date. Schema-level only: the
     * workflow refuses non-UZS purchase orders in S12 (D1).
     */
    public function imported(string $currency = 'USD', float $exchangeRate = 12650): static
    {
        return $this->state(fn (array $attributes): array => [
            'currency' => $currency, 'exchange_rate' => $exchangeRate, 'exchange_rate_date' => today(),
        ]);
    }
}
