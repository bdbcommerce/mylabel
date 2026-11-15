<?php

namespace App\Models;

use Database\Factories\TelegramConversationReadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How far one staff user has read a Telegram conversation (user, 2026-10-23: unread is per staff user).
 */
#[Fillable(['telegram_conversation_id', 'user_id', 'last_read_message_id', 'read_at'])]
class TelegramConversationRead extends Model
{
    /** @use HasFactory<TelegramConversationReadFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_read_message_id' => 'integer',
            'read_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<TelegramConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(TelegramConversation::class, 'telegram_conversation_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
