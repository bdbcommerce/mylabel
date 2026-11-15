<?php

namespace App\Services\Website;

use App\Enums\PageStatus;
use App\Models\Page;
use Illuminate\Database\Eloquent\Collection;

/**
 * The fixed information pages as the shop sees them (S6; rendered in pass 2): published and complete in the visitor's
 * language, else a 404 and no footer link there. Each page comes with only that language's translation loaded.
 */
class ShopPages
{
    /**
     * The page at /{key} in $locale, or null.
     */
    public function find(string $key, string $locale): ?Page
    {
        if (! in_array($key, Page::KEYS, true)) {
            return null;
        }

        return $this->visible($locale)->firstWhere('key', $key);
    }

    /**
     * Footer links: the visible pages in Page::KEYS order.
     *
     * @return Collection<int, Page>
     */
    public function footer(string $locale): Collection
    {
        return $this->visible($locale);
    }

    /**
     * Keys of the visible pages in $locale, in Page::KEYS order (one query; header/footer links).
     *
     * @return list<string>
     */
    public function visibleKeys(string $locale): array
    {
        $keys = Page::query()->where('status', PageStatus::Published)->completeIn($locale)->pluck('key')->all();

        return array_values(array_intersect(Page::KEYS, $keys));
    }

    /**
     * Whether the privacy policy can be linked from the consent checkboxes (no dead link when it is hidden).
     */
    public function privacyUrl(string $locale): ?string
    {
        return $this->find(Page::PRIVACY, $locale)?->shopPath($locale);
    }

    /**
     * @return Collection<int, Page>
     */
    private function visible(string $locale): Collection
    {
        return Page::query()
            ->where('status', PageStatus::Published)
            ->completeIn($locale)
            ->with(['translations' => fn ($translations) => $translations->where('locale', $locale)])
            ->get()
            ->sortBy(fn (Page $page): int => (int) array_search($page->key, Page::KEYS, true))
            ->values();
    }
}
