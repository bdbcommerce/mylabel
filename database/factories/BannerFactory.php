<?php

namespace Database\Factories;

use App\Models\Banner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Banner>
 */
class BannerFactory extends Factory
{
    /**
     * Define the model's default state: a live slide with an uz title only, no link, no dates.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => ['uz' => fake()->sentence(3)],
            'text' => ['uz' => fake()->sentence(8)],
            'button_text' => [],
            'link' => null,
            'desktop_image' => Banner::DIRECTORY.'/'.fake()->uuid().'.jpg',
            'phone_image' => null,
            'is_enabled' => true,
            'starts_on' => null,
            'ends_on' => null,
            'position' => 0,
        ];
    }

    /**
     * Titles, texts and button texts in every language, with a shop link.
     */
    public function translated(string $link = '/catalog/labels'): static
    {
        return $this->state(fn (array $attributes): array => [
            'title' => ['uz' => 'Termoetiketkalar zaxirada', 'ru' => 'Термоэтикетки в наличии', 'en' => 'Thermal labels in stock'],
            'text' => ['uz' => 'Har qanday oʻlcham, 2 kunda yetkazamiz.', 'ru' => 'Любой размер, доставка за 2 дня.', 'en' => 'Any size, delivered in 2 days.'],
            'button_text' => ['uz' => 'Katalogga', 'ru' => 'В каталог', 'en' => 'To the catalog'],
            'link' => $link,
        ]);
    }

    public function off(): static
    {
        return $this->state(fn (array $attributes): array => ['is_enabled' => false]);
    }

    public function scheduled(int $inDays = 5): static
    {
        return $this->state(fn (array $attributes): array => ['starts_on' => today()->addDays($inDays)]);
    }

    public function ended(): static
    {
        return $this->state(fn (array $attributes): array => ['starts_on' => today()->subDays(20), 'ends_on' => today()->subDay()]);
    }

    public function withPhoneImage(): static
    {
        return $this->state(fn (array $attributes): array => ['phone_image' => Banner::DIRECTORY.'/'.fake()->uuid().'.jpg']);
    }
}
