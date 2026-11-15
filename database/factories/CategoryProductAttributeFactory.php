<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\CategoryProductAttribute;
use App\Models\ProductAttribute;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CategoryProductAttribute>
 */
class CategoryProductAttributeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'product_attribute_id' => ProductAttribute::factory(),
            'is_filterable' => true,
            'sort' => 0,
        ];
    }
}
