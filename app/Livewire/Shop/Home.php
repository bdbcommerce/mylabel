<?php

namespace App\Livewire\Shop;

use App\Enums\PostType;
use App\Services\Shop\ConsumablesFinder;
use App\Services\Shop\ProductCards;
use App\Services\Shop\SaasShowcase;
use App\Services\Shop\Storefront;
use App\Services\Website\BannerSlider;
use App\Services\Website\HomeBadgeTabs;
use App\Services\Website\PublishedPosts;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Storefront home (/): the hero slider from CRM → Website → Banners (S6; the standard hero stays when no slide is
 * live in the visitor's language), the "find consumables for my printer" block (by model or by label size, plain GET
 * forms into the consumables finder), the custom-label banner (x-shop.label-widget) and the catalog's top-level
 * categories as tiles, the badge-driven product tabs (S6, HomeBadgeTabs; hidden when empty), the SaaS banner with a
 * compact calculator (S3), client cases and news/articles (S6; each block hidden when empty), the dealer band and the
 * Telegram channel block (S5).
 */
#[Layout('layouts::shop')]
class Home extends Component
{
    public const HOME_POSTS = 3;

    public function render(Storefront $storefront, ConsumablesFinder $finder, SaasShowcase $saas, BannerSlider $slider, HomeBadgeTabs $badgeTabs, ProductCards $cards, PublishedPosts $posts): View
    {
        $locale = app()->getLocale();
        $printers = $finder->printers();
        $tabs = $badgeTabs->tabs();
        $tabProducts = new Collection(collect($tabs)->flatten(1)->unique('id')->values()->all());

        $latest = $posts->latestByType($locale, [PostType::News, PostType::Article, PostType::Case], self::HOME_POSTS);
        $cases = $latest[PostType::Case->value] ?? new Collection;
        unset($latest[PostType::Case->value]);

        return view('livewire.shop.home', [
            'slides' => $slider->liveFor($locale),
            'categories' => $storefront->menu(),
            'productCounts' => $storefront->productCounts(),
            'printers' => $printers,
            'popular' => $printers->take(4),
            'cores' => $finder->coreOptions(),
            'badgeTabs' => $tabs,
            'tabCards' => $cards->present($tabProducts),
            'saasBanner' => $saas->banner($locale),
            'cases' => $cases,
            'news' => $latest,
            'telegramChannel' => $storefront->telegramChannelUrl(),
            'dealerViaTelegram' => $storefront->dealerUrl() !== null,
        ])->layoutData(['seo' => [
            'description' => __('shop.meta.description'),
            'canonical' => route('shop.home'),
            'robots' => 'index, follow',
            'og_type' => 'website',
        ]]);
    }
}
