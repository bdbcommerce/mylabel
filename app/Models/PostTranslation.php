<?php

namespace App\Models;

use App\Services\Website\RichText;
use Database\Factories\PostTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A post in one language. body is sanitized HTML; is_complete (title and text) follows them as they are set.
 */
#[Fillable([
    'post_id', 'locale', 'title', 'summary', 'body', 'seo_title', 'seo_description',
])]
class PostTranslation extends Model
{
    /** @use HasFactory<PostTranslationFactory> */
    use HasFactory;

    public const TITLE_MAX = 160;

    public const SUMMARY_MAX = 240;

    public const SEO_TITLE_MAX = 70;

    public const SEO_DESCRIPTION_MAX = 300;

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
     * The card text: the summary, else the start of the first paragraph.
     */
    public function cardSummary(int $limit = PostTranslation::SUMMARY_MAX): string
    {
        return filled($this->summary) ? (string) $this->summary : RichText::excerpt($this->body, $limit);
    }

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
