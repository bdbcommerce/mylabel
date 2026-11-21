<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Product;
use App\Models\SupplierProductAlias;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierProductAlias>
 */
class SupplierProductAliasFactory extends Factory
{
    /**
     * Define the model's default state: a supplier's own wording of one of our products.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $text = 'Риббон '.fake()->randomElement(['wax', 'wax/resin', 'resin']).' '.fake()->numberBetween(40, 110).'мм x '.fake()->numberBetween(74, 450).'м';

        return [
            'company_id' => Company::factory()->supplier(),
            'text' => $text,
            'key' => SupplierProductAlias::keyFor($text),
            'product_id' => Product::factory(),
        ];
    }
}
