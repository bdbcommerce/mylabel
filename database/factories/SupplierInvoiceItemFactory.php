<?php

namespace Database\Factories;

use App\Enums\MatchState;
use App\Models\Product;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Services\Documents\DocumentTotals;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierInvoiceItem>
 */
class SupplierInvoiceItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'supplier_invoice_id' => SupplierInvoice::factory(),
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
            'raw_description' => null,
            'match_state' => MatchState::Unmatched,
        ];
    }

    public function matched(): static
    {
        return $this->state(fn (array $attributes): array => ['match_state' => MatchState::Matched]);
    }

    public function priceMismatch(): static
    {
        return $this->state(fn (array $attributes): array => ['match_state' => MatchState::PriceMismatch]);
    }
}
