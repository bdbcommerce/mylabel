<?php

namespace Database\Factories;

use App\Models\TelegramBusinessConnection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TelegramBusinessConnection>
 */
class TelegramBusinessConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $ownerId = fake()->unique()->numberBetween(100_000_000, 999_999_999);

        return [
            'connection_id' => Str::random(24),
            'telegram_user_id' => $ownerId,
            'user_chat_id' => $ownerId,
            'owner_name' => 'MyLabel Savdo',
            'owner_username' => 'mylabel_uz',
            'can_reply' => true,
            'is_enabled' => true,
            'rights' => ['can_reply' => true, 'can_read_messages' => true],
            'connected_at' => now()->subDays(10),
        ];
    }

    public function cannotReply(): static
    {
        return $this->state(fn (array $attributes): array => ['can_reply' => false, 'rights' => ['can_reply' => false]]);
    }

    public function disabled(): static
    {
        return $this->state(fn (array $attributes): array => ['is_enabled' => false]);
    }
}
