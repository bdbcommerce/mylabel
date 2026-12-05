<?php

namespace Database\Factories;

use App\Models\OfferTemplate;
use Database\Seeders\BaseDataSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OfferTemplate>
 */
class OfferTemplateFactory extends Factory
{
    /**
     * Complete uz/ru/en texts of a standard commercial offer.
     *
     * @var array<string, array<string, string>>
     */
    public const STANDARD_TEXTS = BaseDataSeeder::STANDARD_TEXTS;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Standart '.fake()->unique()->numberBetween(1, 9999),
            'accent_color' => OfferTemplate::DEFAULT_ACCENT,
            'signatory_name' => 'Rustam Aliyev',
            'texts' => self::STANDARD_TEXTS,
            'columns' => OfferTemplate::COLUMNS,
            'is_default' => false,
            'is_active' => true,
        ];
    }

    public function asDefault(): static
    {
        return $this->state(fn (array $attributes): array => ['is_default' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['is_active' => false]);
    }

    /**
     * Only these languages have texts (the others are empty).
     *
     * @param  list<string>  $locales
     */
    public function onlyLanguages(array $locales): static
    {
        return $this->state(fn (array $attributes): array => [
            'texts' => array_intersect_key(self::STANDARD_TEXTS, array_flip($locales)),
        ]);
    }
}
