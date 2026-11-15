<?php

namespace App\Models;

use App\Enums\CaseIndustry;
use App\Enums\PostStatus;
use App\Enums\PostType;
use App\Models\Concerns\HasWebsiteTranslations;
use App\Services\Shop\ShopLocale;
use Database\Factories\PostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * A shop post (S6, user 2026-11-04): news, article or client case. Texts per language in post_translations (uz
 * required to publish; ru/en optional, hidden in that language until complete). Visible on the shop when published,
 * published_at has passed and the language is complete; "Scheduled" = published with a future date (not stored).
 * Slug unique across all posts, deleted ones included (the unique index). Written by App\Services\Website\PostEditor;
 * read by the shop through App\Services\Website\PublishedPosts.
 */
#[Fillable([
    'type', 'slug', 'status', 'published_at', 'first_published_at', 'cover_image', 'client_name', 'industry',
    'created_by', 'updated_by',
])]
class Post extends Model
{
    /** @use HasFactory<PostFactory> */
    use HasFactory, HasWebsiteTranslations, SoftDeletes;

    public const DISK = 'public';

    public const DIRECTORY = 'website/posts';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PostType::class,
            'status' => PostStatus::class,
            'industry' => CaseIndustry::class,
            'published_at' => 'datetime',
            'first_published_at' => 'datetime',
        ];
    }

    public static function directory(int $postId): string
    {
        return self::DIRECTORY."/{$postId}";
    }

    /**
     * Published and its publish date has passed (scheduled posts excluded).
     *
     * @param  Builder<self>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', PostStatus::Published)->where('published_at', '<=', now());
    }

    /**
     * draft, scheduled or published.
     */
    public function displayStatus(): string
    {
        return PostStatus::displayKey($this->status, $this->published_at);
    }

    public function isScheduled(): bool
    {
        return $this->displayStatus() === 'scheduled';
    }

    /**
     * Visible on the shop in this language right now.
     */
    public function isVisibleIn(string $locale): bool
    {
        return $this->displayStatus() === 'published' && $this->isCompleteIn($locale);
    }

    /**
     * The shop path of this post in a language (/news/{slug}, /ru/cases/{slug}).
     */
    public function shopPath(string $locale): string
    {
        $prefix = ShopLocale::prefix($locale);

        return ($prefix === '' ? '' : '/'.$prefix).'/'.$this->type->pathSegment().'/'.$this->slug;
    }

    public function coverUrl(): ?string
    {
        return $this->cover_image ? Storage::disk(self::DISK)->url($this->cover_image) : null;
    }

    /**
     * @return HasMany<PostTranslation, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(PostTranslation::class);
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
