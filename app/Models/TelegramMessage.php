<?php

namespace App\Models;

use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramMessageType;
use App\Enums\TelegramSource;
use Database\Factories\TelegramMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A stored Telegram message. Files are referenced by Telegram file_id only, never downloaded into storage.
 */
#[Fillable([
    'telegram_conversation_id', 'source', 'direction', 'telegram_message_id', 'business_connection_id',
    'sender_telegram_id', 'sender_name', 'sent_by_bot', 'type', 'text', 'file_id', 'file_unique_id', 'file_name',
    'mime_type', 'file_size', 'meta', 'sent_at', 'edited_at', 'deleted_in_telegram_at',
])]
class TelegramMessage extends Model
{
    /** @use HasFactory<TelegramMessageFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => TelegramSource::class,
            'direction' => TelegramMessageDirection::class,
            'type' => TelegramMessageType::class,
            'telegram_message_id' => 'integer',
            'sender_telegram_id' => 'integer',
            'sent_by_bot' => 'boolean',
            'file_size' => 'integer',
            'meta' => 'array',
            'sent_at' => 'datetime',
            'edited_at' => 'datetime',
            'deleted_in_telegram_at' => 'datetime',
        ];
    }

    /**
     * Keep the conversation's last incoming message id current (the unread badges compare read markers with it).
     */
    protected static function booted(): void
    {
        static::created(function (TelegramMessage $message): void {
            if ($message->direction !== TelegramMessageDirection::In) {
                return;
            }

            TelegramConversation::whereKey($message->telegram_conversation_id)
                ->where(fn ($query) => $query->whereNull('last_inbound_message_id')->orWhere('last_inbound_message_id', '<', $message->id))
                ->update(['last_inbound_message_id' => $message->id]);
        });
    }

    public function hasFile(): bool
    {
        return filled($this->file_id);
    }

    /**
     * @return BelongsTo<TelegramConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(TelegramConversation::class, 'telegram_conversation_id');
    }
}
