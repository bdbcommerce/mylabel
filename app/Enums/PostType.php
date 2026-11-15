<?php

namespace App\Enums;

/**
 * Kind of shop post (S6): news and articles share /news/{slug}, client cases live at /cases/{slug}.
 */
enum PostType: string
{
    case News = 'news';
    case Article = 'article';
    case Case = 'case';

    public function label(): string
    {
        return __("cms.posts.types.{$this->value}");
    }

    /**
     * The shop path segment of this type's pages (pass 2 registers the routes).
     */
    public function pathSegment(): string
    {
        return $this === self::Case ? 'cases' : 'news';
    }

    /**
     * Post types sharing a shop address space with $segment ("news" → news + articles, "cases" → cases).
     *
     * @return list<self>
     */
    public static function forPathSegment(string $segment): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type->pathSegment() === $segment));
    }
}
