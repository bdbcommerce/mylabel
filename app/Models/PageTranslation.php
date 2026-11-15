<?php

namespace App\Models;

use App\Services\Website\RichText;
use Database\Factories\PageTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A page in one language. body is sanitized HTML; is_complete (title and text) follows them as they are set.
 */
#[Fillable([
    'page_id', 'locale', 'title', 'body', 'seo_title', 'seo_description',
])]
class PageTranslation extends Model
{
    /** @use HasFactory<PageTranslationFactory> */
    use HasFactory;

    /**
     * is_complete follows title and body as they are set (a mutator, not a model event, so seeding without events
     * keeps it right too).
     *
     * @return Attribute<string|null, array<string, mixed>>
     */
    protected function title(): Attribute
    {
        return Attribute::set(fn (?string $value, array $attributes): array => [
            'title' => $value,
            'is_complete' => self::completeness($value, $attributes['body'] ?? null),
        ]);
    }

    /**
     * @return Attribute<string|null, array<string, mixed>>
     */
    protected function body(): Attribute
    {
        return Attribute::set(fn (?string $value, array $attributes): array => [
            'body' => $value,
            'is_complete' => self::completeness($attributes['title'] ?? null, $value),
        ]);
    }

    public static function completeness(?string $title, ?string $body): bool
    {
        return filled(trim((string) $title)) && RichText::hasContent($body);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_complete' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Page, $this>
     */
    public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class);
    }
}
