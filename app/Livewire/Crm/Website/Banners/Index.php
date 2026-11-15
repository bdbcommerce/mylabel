<?php

namespace App\Livewire\Crm\Website\Banners;

use App\Models\Banner;
use App\Services\Website\BannerSlider;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Banners list (S6): "On the slider" (live and scheduled, in slider order, at most 5, with a places meter and
 * move up/down) and "Off or ended" (newest first). website.view; New slide and moving need website.manage.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    public ?string $notice = null;

    /** Polite live-region text after a move ("Moved to place 2"). */
    public string $announcement = '';

    public function mount(): void
    {
        $this->authorize('website.view');

        $this->notice = session('website.notice');
    }

    /**
     * Move a slide on the slider one place earlier (-1) or later (+1).
     */
    public function move(int $bannerId, int $direction): void
    {
        $slider = app(BannerSlider::class);
        $this->authorize('website.manage');

        $banner = Banner::query()->findOrFail($bannerId);

        if ($slider->move($banner, $direction)) {
            $place = $slider->onSlider()->search(fn (Banner $slide): bool => $slide->id === $banner->id);
            $this->announcement = __('cms.banners.list.moved', ['place' => $place + 1]);
        }
    }

    public function render(): View
    {
        $slider = app(BannerSlider::class);
        $onSlider = $slider->onSlider();

        return view('livewire.crm.website.banners.index', [
            'onSlider' => $onSlider,
            'offOrEnded' => $slider->offOrEnded(),
            'placesUsed' => $onSlider->count(),
            'maxPlaces' => BannerSlider::MAX_ON,
            'canManage' => auth()->user()->can('website.manage'),
        ])->title(__('crm.nav.website-banners'));
    }
}
