<?php

namespace App\Services\Website;

use App\Models\Banner;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/**
 * Saving a slide turned on would put a 6th slide on the home slider (S6 max-5 rule). Carries the slides that hold the
 * places, so the form can link them.
 */
class SliderFull extends RuntimeException
{
    /**
     * @param  Collection<int, Banner>  $onSlider
     */
    public function __construct(public readonly Collection $onSlider)
    {
        parent::__construct('The home slider can show at most '.BannerSlider::MAX_ON.' slides.');
    }
}
