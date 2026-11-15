<?php

namespace App\Services\Website;

use App\Enums\PostType;
use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Posts as the shop sees them (S6; the shop pages come in pass 2): published, publish date passed, complete in the
 * visitor's language, newest first. Each post comes with only that language's translation loaded, so
 * $post->translation($locale) is what the page prints.
 */
class PublishedPosts
{
    /**
     * @param  list<PostType>  $types  none = every type
     * @return Builder<Post>
     */
    public function query(string $locale, array $types = []): Builder
    {
        return Post::query()
            ->published()
            ->completeIn($locale)
            ->when($types !== [], fn (Builder $query) => $query->whereIn('type', $types))
            ->with(['translations' => fn ($translations) => $translations->where('locale', $locale)])
            ->orderByDesc('published_at')
            ->orderByDesc('id');
    }

    /**
     * The newest posts (home news block, cards).
     *
     * @param  list<PostType>  $types
     * @return Collection<int, Post>
     */
    public function latest(string $locale, array $types = [], int $limit = 6): Collection
    {
        return $this->query($locale, $types)->limit($limit)->get();
    }

    /**
     * The newest $perType posts of each type in one query (home blocks), keyed by type value; empty types left out.
     *
     * @param  list<PostType>  $types
     * @return array<string, Collection<int, Post>>
     */
    public function latestByType(string $locale, array $types, int $perType = 3): array
    {
        $recent = $this->query($locale, $types)->limit($perType * count($types) * 10)->get();
        $byType = [];

        foreach ($types as $type) {
            $items = $recent->filter(fn (Post $post): bool => $post->type === $type)->take($perType)->values();

            if ($items->isNotEmpty()) {
                $byType[$type->value] = new Collection($items->all());
            }
        }

        return $byType;
    }

    /**
     * The post at /{segment}/{slug} in $locale ("news" → news and articles, "cases" → client cases), or null (404).
     */
    public function find(string $segment, string $slug, string $locale): ?Post
    {
        $types = PostType::forPathSegment($segment);

        if ($types === []) {
            return null;
        }

        return $this->query($locale, $types)->where('slug', $slug)->first();
    }
}
