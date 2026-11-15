<?php

namespace App\Models;

use Database\Factories\TelegramBusinessConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The assistant bot's Telegram Business connection to an account (the company's main profile). Messages arrive
 * through it only when it is trusted: enabled and owned by an id in TELEGRAM_BUSINESS_ACCOUNT_IDS.
 */
#[Fillable([
    'connection_id', 'telegram_user_id', 'user_chat_id', 'owner_name', 'owner_username', 'can_reply', 'is_enabled',
    'rights', 'connected_at',
])]
class TelegramBusinessConnection extends Model
{
    /** @use HasFactory<TelegramBusinessConnectionFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'user_chat_id' => 'integer',
            'can_reply' => 'boolean',
            'is_enabled' => 'boolean',
            'rights' => 'array',
            'connected_at' => 'datetime',
        ];
    }

    /**
     * Enabled and owned by one of the configured main accounts. Fails closed: with no ids configured, nothing is.
     */
    public function isTrusted(): bool
    {
        return $this->is_enabled && in_array($this->telegram_user_id, self::trustedOwnerIds(), true);
    }

    /**
     * @return list<int>
     */
    public static function trustedOwnerIds(): array
    {
        return collect(config('services.telegram.business_account_ids', []))
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return HasMany<TelegramConversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(TelegramConversation::class);
    }
}
