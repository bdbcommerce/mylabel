<?php

namespace App\Enums;

/**
 * Where a home slider slide stands today (S6). Computed at read time from is_enabled and the dates, never stored, so
 * an ended slide leaves the slider without a cron.
 */
enum BannerState: string
{
    case Live = 'live';
    case Scheduled = 'scheduled';
    case Off = 'off';
    case Ended = 'ended';

    public function label(): string
    {
        return __("cms.banners.states.{$this->value}");
    }

    /**
     * Badge tone: live ok, scheduled info, off and ended muted.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Live => 'ok',
            self::Scheduled => 'info',
            self::Off, self::Ended => 'muted',
        };
    }

    /**
     * Takes one of the 5 slider places: on and not ended (live or scheduled).
     */
    public function usesSliderPlace(): bool
    {
        return $this === self::Live || $this === self::Scheduled;
    }
}
