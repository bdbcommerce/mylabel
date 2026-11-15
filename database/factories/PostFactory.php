<?php

namespace Database\Factories;

use App\Enums\CaseIndustry;
use App\Enums\PostStatus;
use App\Enums\PostType;
use App\Models\Post;
use App\Models\PostTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Post>
 */
class PostFactory extends Factory
{
    /**
     * Define the model's default state: a news draft with no texts (add them with translated()).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => PostType::News,
            'slug' => Str::slug(fake()->unique()->words(4, true)).'-'.fake()->unique()->numberBetween(1, 999999),
            'status' => PostStatus::Draft,
            'published_at' => null,
            'first_published_at' => null,
            'cover_image' => null,
            'client_name' => null,
            'industry' => null,
        ];
    }

    public function type(PostType $type): static
    {
        return $this->state(fn (array $attributes): array => ['type' => $type]);
    }

    public function article(): static
    {
        return $this->type(PostType::Article);
    }

    public function clientCase(): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => PostType::Case,
            'client_name' => fake()->company(),
            'industry' => fake()->randomElement(CaseIndustry::cases()),
        ]);
    }

    /**
     * Published $daysAgo days ago (0 = now).
     */
    public function published(int $daysAgo = 1): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => PostStatus::Published,
            'published_at' => now()->subDays($daysAgo),
            'first_published_at' => now()->subDays($daysAgo),
        ]);
    }

    /**
     * Published with a publish date $inDays ahead ("Scheduled").
     */
    public function scheduled(int $inDays = 3): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => PostStatus::Published,
            'published_at' => now()->addDays($inDays),
            'first_published_at' => now(),
        ]);
    }

    /**
     * Complete texts (title + text) in each of $locales.
     *
     * @param  list<string>  $locales
     */
    public function translated(array $locales = ['uz']): static
    {
        return $this->afterCreating(function (Post $post) use ($locales): void {
            foreach ($locales as $locale) {
                PostTranslation::factory()->for($post)->create(['locale' => $locale]);
            }
        });
    }
}
