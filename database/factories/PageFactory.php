<?php

namespace Database\Factories;

use App\Enums\PageStatus;
use App\Models\Page;
use App\Models\PageTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Page>
 */
class PageFactory extends Factory
{
    /**
     * Define the model's default state: a hidden page with the first free key of Page::KEYS.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fake()->unique()->randomElement(Page::KEYS),
            'status' => PageStatus::Hidden,
        ];
    }

    public function key(string $key): static
    {
        return $this->state(fn (array $attributes): array => ['key' => $key]);
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => PageStatus::Published]);
    }

    /**
     * Complete texts in each of $locales.
     *
     * @param  list<string>  $locales
     */
    public function translated(array $locales = ['uz']): static
    {
        return $this->afterCreating(function (Page $page) use ($locales): void {
            foreach ($locales as $locale) {
                PageTranslation::factory()->for($page)->create(['locale' => $locale]);
            }
        });
    }
}
