<?php

namespace App\Models;

use App\Services\Telegram\TelegramLocale;
use Database\Factories\TelegramAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Telegram person who wrote to the main account or to the assistant bot (one row per Telegram user id).
 */
#[Fillable([
    'telegram_user_id', 'first_name', 'last_name', 'username', 'language_code', 'is_bot', 'phone',
    'phone_verified_at', 'user_id', 'lead_id', 'greeted_at', 'last_seen_at',
])]
class TelegramAccount extends Model
{
    /** @use HasFactory<TelegramAccountFactory> */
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
            'is_bot' => 'boolean',
            'phone_verified_at' => 'datetime',
            'greeted_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * Create or refresh the row from a Telegram User object (name, username and language can change).
     *
     * @param  array<string, mixed>  $from
     */
    public static function remember(array $from): self
    {
        $account = self::firstOrCreate(['telegram_user_id' => (int) $from['id']], self::profileFrom($from));

        if (! $account->wasRecentlyCreated) {
            $account->fill(self::profileFrom($from));
        }

        $account->last_seen_at = now();
        $account->save();

        return $account;
    }

    /**
     * @param  array<string, mixed>  $from
     * @return array<string, mixed>
     */
    private static function profileFrom(array $from): array
    {
        return array_filter([
            'first_name' => isset($from['first_name']) ? mb_substr((string) $from['first_name'], 0, 255) : null,
            'last_name' => isset($from['last_name']) ? mb_substr((string) $from['last_name'], 0, 255) : null,
            'username' => isset($from['username']) ? mb_substr((string) $from['username'], 0, 255) : null,
            'language_code' => isset($from['language_code']) ? mb_substr((string) $from['language_code'], 0, 16) : null,
            'is_bot' => (bool) ($from['is_bot'] ?? false),
        ], fn (mixed $value): bool => $value !== null);
    }

    public function displayName(): string
    {
        $name = trim(($this->first_name ?? '').' '.($this->last_name ?? ''));

        return $name !== '' ? $name : ($this->username !== null ? '@'.$this->username : (string) $this->telegram_user_id);
    }

    /**
     * Bot texts language: the linked user's profile language, else Telegram's language_code (uz/ru/en), else uz.
     */
    public function preferredLocale(): string
    {
        return $this->user?->locale !== null
            ? $this->user->preferredLocale()
            : TelegramLocale::fromLanguageCode($this->language_code);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return HasMany<TelegramConversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(TelegramConversation::class);
    }

    /**
     * @return HasMany<CompanyRegistration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(CompanyRegistration::class);
    }
}
