<?php

namespace App\Models;

use App\Enums\TelegramSource;
use Database\Factories\TelegramConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Telegram chat: with the main account through Business (main_profile) or with the assistant bot (bot).
 */
#[Fillable([
    'source', 'telegram_business_connection_id', 'chat_id', 'chat_key', 'telegram_account_id', 'messages_count',
    'last_message_at', 'last_inbound_message_id',
])]
class TelegramConversation extends Model
{
    /** @use HasFactory<TelegramConversationFactory> */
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
            'chat_id' => 'integer',
            'messages_count' => 'integer',
            'last_message_at' => 'datetime',
            'last_inbound_message_id' => 'integer',
        ];
    }

    public static function keyFor(TelegramSource $source, int $chatId, ?TelegramBusinessConnection $connection = null): string
    {
        return $source === TelegramSource::MainProfile
            ? "main:{$connection?->id}:{$chatId}"
            : "bot:{$chatId}";
    }

    /**
     * @return BelongsTo<TelegramAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class, 'telegram_account_id');
    }

    /**
     * @return BelongsTo<TelegramBusinessConnection, $this>
     */
    public function businessConnection(): BelongsTo
    {
        return $this->belongsTo(TelegramBusinessConnection::class, 'telegram_business_connection_id');
    }

    /**
     * @return HasMany<TelegramMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(TelegramMessage::class);
    }

    /**
     * @return HasMany<TelegramConversationRead, $this>
     */
    public function reads(): HasMany
    {
        return $this->hasMany(TelegramConversationRead::class);
    }
}
