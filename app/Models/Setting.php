<?php

namespace App\Models;

use Database\Factories\SettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * Key/value application setting (PO approval threshold, match tolerances, default VAT).
 *
 * lookup() is cached forever per key; saving or deleting a setting through the model forgets its entry
 * (also when the key itself changes). Write settings through the model, never with a raw query builder.
 */
#[Fillable([
    'key', 'value', 'updated_by',
])]
class Setting extends Model
{
    /** @use HasFactory<SettingFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        $forget = function (Setting $setting): void {
            Cache::forget(self::cacheKey($setting->key));

            if ($setting->isDirty('key') || $setting->wasChanged('key')) {
                Cache::forget(self::cacheKey((string) $setting->getOriginal('key')));
            }
        };

        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'json',
        ];
    }

    /**
     * The stored value of a setting, or $default when it isn't set. A missing key is cached too (as "not set").
     */
    public static function lookup(string $key, mixed $default = null): mixed
    {
        /** @var array{exists: bool, value: mixed} $entry */
        $entry = Cache::rememberForever(self::cacheKey($key), function () use ($key): array {
            $setting = static::query()->where('key', $key)->first();

            return ['exists' => $setting !== null, 'value' => $setting?->value];
        });

        return $entry['value'] ?? $default;
    }

    public static function cacheKey(string $key): string
    {
        return "setting.{$key}";
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
