<?php

namespace Database\Factories;

use App\Models\Post;
use App\Models\PostTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PostTranslation>
 */
class PostTranslationFactory extends Factory
{
    /**
     * Define the model's default state: a complete uz text.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'post_id' => Post::factory(),
            'locale' => 'uz',
            'title' => fake()->sentence(5),
            'summary' => null,
            'body' => '<p>'.fake()->paragraph(4).'</p><p>'.fake()->paragraph(3).'</p>',
            'seo_title' => null,
            'seo_description' => null,
        ];
    }

    /**
     * A title but no text yet (incomplete: hidden in that language).
     */
    public function titleOnly(): static
    {
        return $this->state(fn (array $attributes): array => ['body' => null]);
    }
}
