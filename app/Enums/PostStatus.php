<?php

namespace App\Enums;

use Carbon\CarbonInterface;

/**
 * Stored status of a shop post (S6). "Scheduled" is not stored: a published post whose publish date is still ahead.
 */
enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    /**
     * What staff see: draft, scheduled or published.
     */
    public static function displayKey(self $status, ?CarbonInterface $publishedAt): string
    {
        if ($status === self::Draft) {
            return 'draft';
        }

        return $publishedAt !== null && $publishedAt->isFuture() ? 'scheduled' : 'published';
    }

    public static function displayLabel(string $key): string
    {
        return __("cms.posts.statuses.{$key}");
    }

    /**
     * Badge tone: draft muted, scheduled info, published ok.
     */
    public static function displayTone(string $key): string
    {
        return match ($key) {
            'scheduled' => 'info',
            'published' => 'ok',
            default => 'muted',
        };
    }
}
