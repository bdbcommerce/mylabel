<?php

namespace Database\Factories;

use App\Enums\TelegramSource;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TelegramConversation>
 */
class TelegramConversationFactory extends Factory
{
    /**
     * Define the model's default state: an assistant bot chat (bot chat id = the person's Telegram id).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source' => TelegramSource::Bot,
            'telegram_account_id' => TelegramAccount::factory(),
            'chat_id' => fn (array $attributes): int => TelegramAccount::find($attributes['telegram_account_id'])->telegram_user_id,
            'chat_key' => fn (array $attributes): string => 'bot:'.$attributes['chat_id'],
            'messages_count' => 0,
            'last_message_at' => now(),
        ];
    }
}
