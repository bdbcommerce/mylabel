<?php

namespace Database\Factories;

use App\Models\TelegramAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TelegramAccount>
 */
class TelegramAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $firstName = fake()->randomElement(['Aziz', 'Dilshod', 'Jasur', 'Sardor', 'Nodira', 'Gulnora', 'Malika', 'Shahlo']);

        return [
            'telegram_user_id' => fake()->unique()->numberBetween(1_000_000_000, 7_999_999_999),
            'first_name' => $firstName,
            'last_name' => fake()->randomElement(['Karimov', 'Yusupova', 'Abdullayev', 'Saidova', null]),
            'username' => Str::lower($firstName).'_'.fake()->numerify('###'),
            'language_code' => fake()->randomElement(['uz', 'ru', 'en', null]),
            'is_bot' => false,
            'last_seen_at' => now(),
        ];
    }

    public function greeted(): static
    {
        return $this->state(fn (array $attributes): array => ['greeted_at' => now()->subDay()]);
    }
}
