<?php

namespace App\Services\Telegram;

use App\Enums\TelegramMessageType;

/**
 * Turns a Telegram Message object into the columns stored in telegram_messages: its type, text/caption, the file
 * reference (file_id, file_unique_id, name, mime, size; never the file itself) and type-specific details.
 */
class MessageParser
{
    /**
     * Media keys checked in this order: an animation message also carries "document", a venue also "location".
     */
    private const FILE_KINDS = [
        'animation' => TelegramMessageType::Other,
        'photo' => TelegramMessageType::Photo,
        'sticker' => TelegramMessageType::Sticker,
        'voice' => TelegramMessageType::Voice,
        'video_note' => TelegramMessageType::Other,
        'video' => TelegramMessageType::Video,
        'audio' => TelegramMessageType::Audio,
        'document' => TelegramMessageType::Document,
    ];

    /**
     * @param  array<string, mixed>  $message
     * @return array{type: TelegramMessageType, text: ?string, file_id: ?string, file_unique_id: ?string, file_name: ?string, mime_type: ?string, file_size: ?int, meta: ?array<string, mixed>}
     */
    public static function parse(array $message): array
    {
        $text = $message['text'] ?? $message['caption'] ?? null;
        $parsed = [
            'type' => TelegramMessageType::Other,
            'text' => is_string($text) ? $text : null,
            'file_id' => null,
            'file_unique_id' => null,
            'file_name' => null,
            'mime_type' => null,
            'file_size' => null,
            'meta' => null,
        ];

        foreach (self::FILE_KINDS as $key => $type) {
            if (! isset($message[$key]) || ! is_array($message[$key])) {
                continue;
            }

            // A photo is a list of sizes, smallest first: keep the largest.
            $file = $key === 'photo' ? (array) end($message[$key]) : $message[$key];

            return array_merge($parsed, [
                'type' => $type,
                'file_id' => isset($file['file_id']) ? (string) $file['file_id'] : null,
                'file_unique_id' => isset($file['file_unique_id']) ? (string) $file['file_unique_id'] : null,
                'file_name' => isset($file['file_name']) ? mb_substr((string) $file['file_name'], 0, 255) : null,
                'mime_type' => isset($file['mime_type']) ? mb_substr((string) $file['mime_type'], 0, 128) : null,
                'file_size' => isset($file['file_size']) ? (int) $file['file_size'] : null,
                'meta' => self::filled([
                    'kind' => $type === TelegramMessageType::Other ? $key : null,
                    'duration' => $file['duration'] ?? null,
                    'width' => $file['width'] ?? null,
                    'height' => $file['height'] ?? null,
                    'title' => $file['title'] ?? null,
                    'performer' => $file['performer'] ?? null,
                    'emoji' => $file['emoji'] ?? null,
                    'set_name' => $file['set_name'] ?? null,
                ]),
            ]);
        }

        if (isset($message['location']) && is_array($message['location'])) {
            return array_merge($parsed, [
                'type' => TelegramMessageType::Location,
                'meta' => self::filled([
                    'latitude' => $message['location']['latitude'] ?? null,
                    'longitude' => $message['location']['longitude'] ?? null,
                    'venue_title' => $message['venue']['title'] ?? null,
                    'venue_address' => $message['venue']['address'] ?? null,
                ]),
            ]);
        }

        if (isset($message['contact']) && is_array($message['contact'])) {
            return array_merge($parsed, [
                'type' => TelegramMessageType::Contact,
                'meta' => self::filled([
                    'phone_number' => $message['contact']['phone_number'] ?? null,
                    'first_name' => $message['contact']['first_name'] ?? null,
                    'last_name' => $message['contact']['last_name'] ?? null,
                    'user_id' => $message['contact']['user_id'] ?? null,
                ]),
            ]);
        }

        if (isset($message['text'])) {
            return array_merge($parsed, ['type' => TelegramMessageType::Text]);
        }

        $kind = collect(['poll', 'dice', 'game', 'story', 'invoice', 'giveaway'])->first(fn (string $key): bool => isset($message[$key]));

        return array_merge($parsed, ['meta' => $kind !== null ? ['kind' => $kind] : null]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|null
     */
    private static function filled(array $values): ?array
    {
        $values = array_filter($values, fn (mixed $value): bool => $value !== null);

        return $values === [] ? null : $values;
    }
}
