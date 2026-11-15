<?php

namespace App\Models;

use App\Enums\VatDisplay;
use Database\Factories\OfferTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * Letterhead and texts of the customer-facing offer document. Offers always render the current template
 * (not frozen at send, user 2026-10-18). Per-language texts are plain text; a language may be used on an
 * offer only when its required texts (title, payment terms, signatory position) are filled (user, 2026-10-18).
 */
#[Fillable([
    'name', 'logo_path', 'signature_path', 'stamp_path', 'preview_image_path', 'accent_color', 'signatory_name',
    'texts', 'columns', 'is_default', 'is_active', 'sort_order', 'created_by', 'updated_by',
])]
class OfferTemplate extends Model
{
    /** @use HasFactory<OfferTemplateFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Per-language text fields, in editor order.
     */
    public const TEXT_FIELDS = ['title', 'intro', 'payment_terms', 'delivery', 'warranty', 'footer', 'position'];

    /**
     * A language counts as filled when these are set; the others are optional and left out when empty.
     */
    public const REQUIRED_TEXTS = ['title', 'payment_terms', 'position'];

    /**
     * Column / block toggles and their defaults. `images` (S11b Q7, off by default): a small product image per line.
     */
    public const COLUMNS = ['sku' => true, 'unit' => true, 'discount' => true, 'vat' => false, 'manager' => true, 'validity' => true, 'images' => false];

    /**
     * How the Price and Amount columns show VAT (VatDisplay values), kept in the same `columns` JSON as the toggles.
     * A template without a value prints incl. VAT, as before (user, 2026-10-24).
     */
    public const VAT_DISPLAY = ['price_vat' => 'incl', 'amount_vat' => 'incl'];

    public const DEFAULT_ACCENT = '#1E3A8A';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'texts' => 'array',
            'columns' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Templates the offer form may offer: active and not deleted.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function usable(Builder $query): void
    {
        $query->where('is_active', true)->orderByDesc('is_default')->orderBy('sort_order')->orderBy('name');
    }

    public static function defaultTemplate(): ?self
    {
        return self::query()->where('is_active', true)->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')->first();
    }

    /**
     * Make this the only default template.
     */
    public function makeDefault(): void
    {
        DB::transaction(function (): void {
            self::query()->whereKeyNot($this->getKey())->where('is_default', true)->update(['is_default' => false]);
            $this->forceFill(['is_default' => true, 'is_active' => true])->save();
        });
    }

    public function text(string $locale, string $field): ?string
    {
        $value = trim((string) ($this->texts[$locale][$field] ?? ''));

        return $value === '' ? null : $value;
    }

    /**
     * How many of the required texts are filled for the language (0..3).
     */
    public function filledRequiredCount(string $locale): int
    {
        return collect(self::REQUIRED_TEXTS)->filter(fn (string $field): bool => $this->text($locale, $field) !== null)->count();
    }

    public function isLanguageComplete(string $locale): bool
    {
        return $this->filledRequiredCount($locale) === count(self::REQUIRED_TEXTS);
    }

    /**
     * Whether nothing at all is filled for the language.
     */
    public function isLanguageEmpty(string $locale): bool
    {
        return collect(self::TEXT_FIELDS)->every(fn (string $field): bool => $this->text($locale, $field) === null);
    }

    /**
     * @return list<string>
     */
    public function completeLanguages(): array
    {
        return array_values(array_filter(config('crm.locales'), fn (string $locale): bool => $this->isLanguageComplete($locale)));
    }

    public function showsColumn(string $column): bool
    {
        return (bool) ($this->columns[$column] ?? self::COLUMNS[$column] ?? false);
    }

    /**
     * VAT display of the Price (price_vat) or Amount (amount_vat) column.
     */
    public function vatDisplay(string $setting): VatDisplay
    {
        return VatDisplay::tryFrom((string) ($this->columns[$setting] ?? '')) ?? VatDisplay::from(self::VAT_DISPLAY[$setting]);
    }

    public function accent(): string
    {
        return preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $this->accent_color) ? strtoupper($this->accent_color) : self::DEFAULT_ACCENT;
    }

    /**
     * WCAG contrast ratio of white text on the colour (#RRGGBB).
     */
    public static function contrastWithWhite(string $hex): float
    {
        if (! preg_match('/^#([0-9A-Fa-f]{2})([0-9A-Fa-f]{2})([0-9A-Fa-f]{2})$/', $hex, $match)) {
            return 1.0;
        }

        $channel = function (string $component): float {
            $value = hexdec($component) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };

        $luminance = 0.2126 * $channel($match[1]) + 0.7152 * $channel($match[2]) + 0.0722 * $channel($match[3]);

        return round(1.05 / ($luminance + 0.05), 2);
    }

    /**
     * @return HasMany<Offer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }
}
