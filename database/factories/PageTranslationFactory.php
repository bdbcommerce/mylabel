<?php

namespace Database\Factories;

use App\Models\Page;
use App\Models\PageTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PageTranslation>
 */
class PageTranslationFactory extends Factory
{
    /**
     * Define the model's default state: a complete uz text.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'page_id' => Page::factory(),
            'locale' => 'uz',
            'title' => fake()->sentence(3),
            'body' => '<p>'.fake()->paragraph(4).'</p>',
            'seo_title' => null,
            'seo_description' => null,
        ];
    }
}
