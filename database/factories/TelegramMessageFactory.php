<?php

namespace Database\Factories;

use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramMessageType;
use App\Enums\TelegramSource;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TelegramMessage>
 */
class TelegramMessageFactory extends Factory
{
    /**
     * Define the model's default state: an incoming text message.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'telegram_conversation_id' => TelegramConversation::factory(),
            'source' => TelegramSource::Bot,
            'direction' => TelegramMessageDirection::In,
            'telegram_message_id' => fake()->unique()->numberBetween(1, 9_999_999),
            'type' => TelegramMessageType::Text,
            'text' => fake()->randomElement(['Assalomu alaykum, printer narxi qancha?', 'Здравствуйте, нужны термоэтикетки 58×40.', 'Hello, do you deliver to Samarkand?']),
            'sent_at' => now(),
        ];
    }

    /**
     * A document with a Telegram file reference (the file itself is never stored).
     */
    public function document(string $fileName = 'schyot.pdf', string $mimeType = 'application/pdf', int $fileSize = 245_000): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => TelegramMessageType::Document,
            'text' => null,
            'file_id' => 'BQACAgIAAxkBAA'.Str::random(40),
            'file_unique_id' => 'AgAD'.Str::random(12),
            'file_name' => $fileName,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
        ]);
    }

    public function outgoing(): static
    {
        return $this->state(fn (array $attributes): array => ['direction' => TelegramMessageDirection::Out]);
    }
}
