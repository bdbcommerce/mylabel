<?php

namespace Database\Factories;

use App\Enums\AttributeType;
use App\Models\ProductAttribute;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductAttribute>
 */
class ProductAttributeFactory extends Factory
{
    /**
     * Define the model's default state: a select attribute with two options.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fake()->unique()->lexify('attr_????????'),
            'type' => AttributeType::Select,
            'unit' => null,
            'options' => [
                ['value' => 'wired', 'labels' => ['uz' => 'Simli', 'ru' => 'Проводной', 'en' => 'Wired']],
                ['value' => 'wireless', 'labels' => ['uz' => 'Simsiz', 'ru' => 'Беспроводной', 'en' => 'Wireless']],
            ],
            'labels' => ['uz' => 'Ulanish', 'ru' => 'Подключение', 'en' => 'Connection'],
        ];
    }

    public function number(string $unit = 'mm'): static
    {
        return $this->state(fn (array $attributes): array => ['type' => AttributeType::Number, 'unit' => $unit, 'options' => null]);
    }

    public function boolean(): static
    {
        return $this->state(fn (array $attributes): array => ['type' => AttributeType::Boolean, 'options' => null]);
    }

    public function multiselect(): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => AttributeType::Multiselect,
            'options' => [
                ['value' => 'usb', 'labels' => ['uz' => 'USB', 'ru' => 'USB', 'en' => 'USB']],
                ['value' => 'ethernet', 'labels' => ['uz' => 'Ethernet', 'ru' => 'Ethernet', 'en' => 'Ethernet']],
                ['value' => 'bluetooth', 'labels' => ['uz' => 'Bluetooth', 'ru' => 'Bluetooth', 'en' => 'Bluetooth']],
            ],
        ]);
    }
}
