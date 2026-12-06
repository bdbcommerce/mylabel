<?php

namespace App\Models;

use App\Enums\PageStatus;
use App\Models\Concerns\HasWebsiteTranslations;
use App\Services\Shop\ShopLocale;
use Database\Factories\PageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A fixed shop information page (S6, user 2026-11-04). The set and the addresses are defined here (KEYS, in footer
 * order) and seeded (WebsitePageSeeder); the CRM never creates or deletes one. Published or hidden; a hidden page, or a
 * language that isn't complete, is a 404 and has no footer link there (App\Services\Website\ShopPages).
 */
#[Fillable([
    'key', 'status', 'updated_by',
])]
class Page extends Model
{
    /** @use HasFactory<PageFactory> */
    use HasFactory, HasWebsiteTranslations;

    public const DISK = 'public';

    public const DIRECTORY = 'website/pages';

    /**
     * The pages, in footer order. The key is also the shop address (/about, /ru/about).
     *
     * @var list<string>
     */
    public const KEYS = ['about', 'delivery', 'contacts', 'career', 'warranty', 'privacy'];

    /** Shows the phone, address and hours from Settings → Company details above its text. */
    public const CONTACTS = 'contacts';

    /** The S4/S5 consent checkboxes link to it while it is visible. */
    public const PRIVACY = 'privacy';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PageStatus::class,
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'key';
    }

    public static function directory(int $pageId): string
    {
        return self::DIRECTORY."/{$pageId}";
    }

    /**
     * Create the rows of KEYS that are missing (hidden, no text). Idempotent.
     */
    public static function ensureAll(): void
    {
        foreach (self::KEYS as $key) {
            self::query()->firstOrCreate(['key' => $key], ['status' => PageStatus::Hidden]);
        }
    }

    /**
     * The CRM name of the page (cms.pages.names.{key}).
     */
    public function name(): string
    {
        return __("cms.pages.names.{$this->key}");
    }

    public function isVisibleIn(string $locale): bool
    {
        return $this->status === PageStatus::Published && $this->isCompleteIn($locale);
    }

    public function shopPath(string $locale): string
    {
        $prefix = ShopLocale::prefix($locale);

        return ($prefix === '' ? '' : '/'.$prefix).'/'.$this->key;
    }

    /**
     * @return HasMany<PageTranslation, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(PageTranslation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
