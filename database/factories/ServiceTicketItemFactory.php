<?php

namespace Database\Factories;

use App\Enums\ServiceItemKind;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Services\Documents\DocumentTotals;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceTicketItem>
 */
class ServiceTicketItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'service_ticket_id' => ServiceTicket::factory(),
            'line_no' => 1,
            'kind' => ServiceItemKind::Part,
            'product_id' => Product::factory()->sparePart(),
            'sku' => fn (array $attributes): ?string => Product::find($attributes['product_id'])?->sku,
            'name' => fn (array $attributes): string => Product::find($attributes['product_id'])?->name ?? 'Taʼmirlash ishi',
            'unit' => 'pcs',
            'qty' => 1,
            'unit_price' => fn (array $attributes): float => (float) (Product::find($attributes['product_id'])?->base_price ?? 250_000),
            // Factory lines are priced automatically: the list price is the price (S15a-2).
            'list_unit_price' => fn (array $attributes): float => (float) $attributes['unit_price'],
            'vat_rate' => 12,
            'line_total' => fn (array $attributes): float => DocumentTotals::line($attributes['qty'], $attributes['unit_price'], 0, $attributes['vat_rate'])['line_total'],
            'vat_amount' => fn (array $attributes): float => DocumentTotals::line($attributes['qty'], $attributes['unit_price'], 0, $attributes['vat_rate'])['vat_amount'],
            'is_billable' => true,
        ];
    }

    public function labour(): static
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => ServiceItemKind::Labour,
            'product_id' => Product::factory()->service(),
            'unit' => 'hour',
        ]);
    }

    public function notBillable(): static
    {
        return $this->state(fn (array $attributes): array => ['is_billable' => false]);
    }
}
