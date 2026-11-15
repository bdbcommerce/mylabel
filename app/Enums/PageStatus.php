<?php

namespace App\Enums;

/**
 * Status of a fixed shop page (S6): a hidden page is a 404 and is left out of the footer.
 */
enum PageStatus: string
{
    case Published = 'published';
    case Hidden = 'hidden';

    public function label(): string
    {
        return __("cms.pages.statuses.{$this->value}");
    }

    public function tone(): string
    {
        return $this === self::Published ? 'ok' : 'muted';
    }
}
