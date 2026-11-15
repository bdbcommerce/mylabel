<?php

namespace Database\Factories;

use App\Models\TelegramConversation;
use App\Models\TelegramConversationRead;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TelegramConversationRead>
 */
class TelegramConversationReadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'telegram_conversation_id' => TelegramConversation::factory(),
            'user_id' => User::factory(),
            'last_read_message_id' => 0,
            'read_at' => now(),
        ];
    }
}
