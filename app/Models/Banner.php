<?php

namespace App\Models;

use App\Enums\BannerState;
use App\Services\Shop\ShopLocale;
use Carbon\CarbonInterface;
use Database\Factories\BannerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A home hero slider slide (S6, user 2026-11-04). Texts are per language (title max 80, text max 160, button max 24);
 * a slide shows in a language only when it has a title there, and with a link every such language needs button text.
 * One link for all languages: a shop path (/catalog/ribbons, shown through the visitor's language prefix) or an
 * https:// address (new tab). Desktop image required (3:1), phone image optional (4:3; phones crop the desktop one
 * without it). Dates are whole Tashkent days, inclusive. App\Services\Website\BannerSlider writes slides (max 5 on).
 */
#[Fillable([
    'title', 'text', 'button_text', 'link', 'desktop_image', 'phone_image', 'is_enabled', 'starts_on', 'ends_on',
    'position', 'created_by', 'updated_by',
])]
class Banner extends Model
{
    /** @use HasFactory<BannerFactory> */
    use HasFactory;

    public const DISK = 'public';

    public const DIRECTORY = 'website/banners';

    public const TITLE_MAX = 80;

    public const TEXT_MAX = 160;

    public const BUTTON_MAX = 24;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'title' => 'array',
            'text' => 'array',
            'button_text' => 'array',
            'is_enabled' => 'boolean',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'position' => 'integer',
        ];
    }

    public static function directory(int $bannerId): string
    {
        return self::DIRECTORY."/{$bannerId}";
    }

    /**
     * Enabled and not ended (live or scheduled): the slides that take one of the 5 places. Dates are compared as
     * day strings, so the query works the same on MySQL DATE columns and SQLite text.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOnSlider(Builder $query, ?CarbonInterface $today = null): void
    {
        $today ??= today();

        $query->where('is_enabled', true)
            ->where(fn (Builder $ends) => $ends->whereNull('ends_on')->orWhere('ends_on', '>=', $today->toDateString()));
    }

    /**
     * On the slider and already started: what visitors see today.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query, ?CarbonInterface $today = null): void
    {
        $today ??= today();

        $query->onSlider($today)
            ->where(fn (Builder $starts) => $starts->whereNull('starts_on')->orWhere('starts_on', '<', $today->copy()->addDay()->toDateString()));
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeInSliderOrder(Builder $query): void
    {
        $query->orderBy('position')->orderBy('id');
    }

    public function state(?CarbonInterface $today = null): BannerState
    {
        $today ??= today();

        return match (true) {
            $this->ends_on !== null && $this->ends_on->lt($today->copy()->startOfDay()) => BannerState::Ended,
            ! $this->is_enabled => BannerState::Off,
            $this->starts_on !== null && $this->starts_on->gt($today->copy()->startOfDay()) => BannerState::Scheduled,
            default => BannerState::Live,
        };
    }

    public function titleFor(string $locale): string
    {
        return trim((string) ($this->title[$locale] ?? ''));
    }

    public function textFor(string $locale): string
    {
        return trim((string) ($this->text[$locale] ?? ''));
    }

    public function buttonFor(string $locale): string
    {
        return trim((string) ($this->button_text[$locale] ?? ''));
    }

    /**
     * Shown to visitors of this language (it has a title there).
     */
    public function isShownIn(string $locale): bool
    {
        return $this->titleFor($locale) !== '';
    }

    /**
     * complete (title, and button text when there is a link), partial (title but no button text while a link is set)
     * or missing (no title: hidden in that language).
     */
    public function languageState(string $locale): string
    {
        return match (true) {
            ! $this->isShownIn($locale) => 'missing',
            filled($this->link) && $this->buttonFor($locale) === '' => 'partial',
            default => 'complete',
        };
    }

    /**
     * Where the button goes for a visitor of $locale: a shop path gets the language prefix (/ru/catalog/ribbons), an
     * https:// address is kept. Null without a link.
     */
    public function href(string $locale): ?string
    {
        $link = trim((string) $this->link);

        if ($link === '') {
            return null;
        }

        if (str_starts_with($link, '/')) {
            $prefix = ShopLocale::prefix($locale);

            return $prefix === '' ? $link : '/'.$prefix.($link === '/' ? '' : $link);
        }

        return $link;
    }

    public function opensInNewTab(): bool
    {
        return filled($this->link) && ! str_starts_with((string) $this->link, '/');
    }

    public function desktopUrl(): ?string
    {
        return $this->desktop_image ? Storage::disk(self::DISK)->url($this->desktop_image) : null;
    }

    /**
     * The phone image, or null (the shop then crops the desktop image to 4:3 from the centre).
     */
    public function phoneUrl(): ?string
    {
        return $this->phone_image ? Storage::disk(self::DISK)->url($this->phone_image) : null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
