<?php

namespace Database\Factories;

use App\Enums\GoodsReceiptStatus;
use App\Models\DocumentSequence;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoodsReceipt>
 */
class GoodsReceiptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('goods_receipt'),
            'status' => GoodsReceiptStatus::Draft,
            'purchase_order_id' => PurchaseOrder::factory()->sent(),
            'company_id' => fn (array $attributes): int => PurchaseOrder::find($attributes['purchase_order_id'])->company_id,
            'warehouse_id' => fn (array $attributes): ?int => PurchaseOrder::find($attributes['purchase_order_id'])->warehouse_id,
            'received_at' => now(),
            'supplier_delivery_note' => fake()->numerify('YuXF-######'),
        ];
    }

    public function status(GoodsReceiptStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function posted(): static
    {
        return $this->status(GoodsReceiptStatus::Posted);
    }

    public function cancelled(): static
    {
        return $this->status(GoodsReceiptStatus::Cancelled);
    }
}
