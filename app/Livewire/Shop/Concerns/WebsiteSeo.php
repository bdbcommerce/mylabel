<?php

namespace App\Livewire\Shop\Concerns;

use App\Models\Page;
use App\Models\Post;
use App\Services\Shop\ShopLocale;

/**
 * Shared language handling of the S6 content pages (posts and fixed pages): hreflang only to the languages where the
 * page is complete (a missing language is a 404 there), and the UZ/RU/EN switch / language bar sent elsewhere for a
 * missing language (QA D3; read from the request attribute "shop.locale_fallbacks" by x-shop.lang-switch and layouts.shop).
 */
trait WebsiteSeo
{
    /**
     * The languages a post or page can be opened in (complete translation).
     *
     * @return list<string>
     */
    protected function completeLocales(Post|Page $record): array
    {
        return $record->translations()->where('is_complete', true)->pluck('locale')->values()->all();
    }

    /**
     * For every shop language this record isn't complete in, point the language switch and bar at $routeName in that
     * language (a list page or the home page) instead of the 404 the same address would give.
     */
    protected function fallBackForMissingLocales(Post|Page $record, string $routeName): void
    {
        $missing = array_diff(ShopLocale::locales(), $this->completeLocales($record));
        $fallbacks = [];

        foreach ($missing as $locale) {
            if (($url = ShopLocale::url($routeName, [], $locale)) !== null) {
                $fallbacks[$locale] = $url;
            }
        }

        request()->attributes->set('shop.locale_fallbacks', $fallbacks);
    }
}
