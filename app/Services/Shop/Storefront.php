<?php

namespace App\Services\Shop;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Settings\CompanyDetails;
use App\Services\Telegram\TelegramBots;
use App\Services\Website\ShopPages;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * What every storefront page shares (layouts.shop, through a view composer): the active theme, the catalog menu
 * built from the CRM's categories, and the shop's contact details. Bound as a singleton, so it is memoised per
 * request.
 */
class Storefront
{
    public const CATALOG_MENU_CACHE_KEY = 'shop.catalog-menu';

    /** Mini App start parameter of the "Become a dealer" link (S5). */
    public const DEALER_START_PARAM = 'dealer';

    /**
     * @var Collection<int, Category>|null
     */
    private ?Collection $menu = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    private ?array $catalogMenu = null;

    /**
     * @var array<string, list<string>>
     */
    private array $infoPages = [];

    /**
     * The active theme preset: the `shop.theme` setting when it names a known preset, else the default (mylabel).
     */
    public function theme(): string
    {
        return $this->themePreview() ?? $this->savedTheme();
    }

    /**
     * Keys of the fixed information pages visible in the current language (S6), for the header, menu and footer
     * links; hidden or untranslated pages are left out. One query, memoised per request.
     *
     * @return list<string>
     */
    public function infoPages(): array
    {
        // Keyed by request too: the singleton outlives a request in tests (and long-running workers).
        return $this->infoPages[spl_object_id(request()).':'.app()->getLocale()] ??= app(ShopPages::class)->visibleKeys(app()->getLocale());
    }

    /**
     * Header / menu / footer link of a company item (about, delivery, contacts, warranty, privacy, news, cases), or
     * null when that page isn't shown in this language.
     */
    public function companyLink(string $item): ?string
    {
        return match ($item) {
            'news' => route('shop.news'),
            'cases' => route('shop.cases'),
            default => in_array($item, $this->infoPages(), true) ? route('shop.page', $item) : null,
        };
    }

    /**
     * The theme every visitor sees (the setting, unknown → default), ignoring a staff preview.
     */
    public function savedTheme(): string
    {
        $theme = Setting::lookup(config('shop.theme_setting'));

        return is_string($theme) && in_array($theme, config('shop.themes'), true) ? $theme : config('shop.default_theme');
    }

    /**
     * A theme preview (S6, CRM → Website → Appearance → "Preview on the shop"): `?theme_preview={preset}` on a full
     * page load, honoured only for a signed-in user with website.view and a known preset, never stored. Null for
     * everyone else, so visitors are never affected. (The "Theme preview" bar on the shop comes with pass 2.)
     */
    public function themePreview(): ?string
    {
        $preview = request()->query('theme_preview');

        if (! is_string($preview) || ! in_array($preview, config('shop.themes'), true)) {
            return null;
        }

        return request()->user()?->can('website.view') ? $preview : null;
    }

    /**
     * Active top-level categories with their active children, both in menu order.
     *
     * @return Collection<int, Category>
     */
    public function menu(): Collection
    {
        return $this->menu ??= Category::query()
            ->active()
            ->topLevel()
            ->ordered()
            ->with(['children' => fn ($query) => $query->active()->ordered()])
            ->get();
    }

    /**
     * The Katalog mega menu (header layer, footer, counts): active top-level categories in menu order, each with its
     * active sub-categories, active-product counts and the brands with most active products in the group. Plain
     * arrays, so the whole tree is cached (config shop.menu_cache_seconds). A cold build is three queries
     * (categories, counts per category, counts per category and brand), whatever the size of the tree. Category and
     * brand saves forget the cache (AppServiceProvider); names are the current locale's (one cache entry per locale); product counts may lag by up to the cache lifetime, so a
     * 1C sync of many products doesn't clear it once per row.
     *
     * @return list<array{id: int, name: string, slug: string, icon: string|null, count: int, promo: string|null, children: list<array{id: int, name: string, slug: string, icon: string|null, count: int}>, brands: list<array{name: string, slug: string, count: int}>}>
     */
    public function catalogMenu(): array
    {
        return $this->catalogMenu ??= Cache::remember(
            self::catalogMenuCacheKey(app()->getLocale()),
            (int) config('shop.menu_cache_seconds'),
            fn (): array => $this->buildCatalogMenu(),
        );
    }

    /**
     * Names in the tree are per locale (Category::displayName()), so each shop language has its own cache entry.
     */
    public static function catalogMenuCacheKey(string $locale): string
    {
        return self::CATALOG_MENU_CACHE_KEY.'.'.$locale;
    }

    public static function forgetCatalogMenu(): void
    {
        foreach (array_unique([...config('crm.locales'), app()->getLocale(), config('app.fallback_locale')]) as $locale) {
            Cache::forget(self::catalogMenuCacheKey($locale));
        }
    }

    /**
     * Active products of each category, its direct sub-categories included: category id => count. Covers the menu's
     * top-level categories and their children (from the cached catalogMenu()).
     *
     * @return array<int, int>
     */
    public function productCounts(): array
    {
        $counts = [];

        foreach ($this->catalogMenu() as $group) {
            $counts[$group['id']] = $group['count'];

            foreach ($group['children'] as $child) {
                $counts[$child['id']] = $child['count'];
            }
        }

        return $counts;
    }

    /**
     * @return list<array{id: int, name: string, slug: string, icon: string|null, count: int, promo: string|null, children: list<array{id: int, name: string, slug: string, icon: string|null, count: int}>, brands: list<array{name: string, slug: string, count: int}>}>
     */
    private function buildCatalogMenu(): array
    {
        $categories = Category::query()->active()->ordered()->get(['id', 'parent_id', 'name', 'name_translations', 'slug', 'icon', 'sort']);
        $childrenOf = $categories->whereNotNull('parent_id')->groupBy('parent_id');

        $perCategory = Product::query()
            ->where('status', ProductStatus::Active)
            ->whereNotNull('category_id')
            ->groupBy('category_id')
            ->selectRaw('category_id, count(*) as aggregate')
            ->pluck('aggregate', 'category_id');

        $brandRows = Product::query()
            ->join('brands', 'brands.id', '=', 'products.brand_id')
            ->where('products.status', ProductStatus::Active)
            ->whereNotNull('products.category_id')
            ->groupBy('products.category_id', 'brands.id', 'brands.name', 'brands.slug')
            ->selectRaw('products.category_id, brands.id as brand_id, brands.name, brands.slug, count(*) as aggregate')
            ->toBase()
            ->get()
            ->groupBy('category_id');

        $promos = config('shop.menu_promos', []);
        $brandLimit = (int) config('shop.menu_brand_limit');
        $menu = [];

        foreach ($categories->whereNull('parent_id') as $group) {
            $children = [];
            $total = (int) ($perCategory[$group->id] ?? 0);
            $brands = [];

            foreach ([$group, ...($childrenOf[$group->id] ?? [])] as $category) {
                foreach ($brandRows[$category->id] ?? [] as $row) {
                    $brands[$row->brand_id] ??= ['name' => (string) $row->name, 'slug' => (string) $row->slug, 'count' => 0];
                    $brands[$row->brand_id]['count'] += (int) $row->aggregate;
                }

                if ($category === $group) {
                    continue;
                }

                $count = (int) ($perCategory[$category->id] ?? 0);
                $total += $count;
                $children[] = ['id' => $category->id, 'name' => $category->displayName(), 'slug' => $category->slug, 'icon' => $category->icon, 'count' => $count];
            }

            $brands = collect($brands)
                ->sortBy([['count', 'desc'], ['name', 'asc']])
                ->take($brandLimit)
                ->values()
                ->all();

            $menu[] = [
                'id' => $group->id,
                'name' => $group->displayName(),
                'slug' => $group->slug,
                'icon' => $group->icon,
                'count' => $total,
                'promo' => $promos[$group->slug] ?? null,
                'children' => $children,
                'brands' => $brands,
            ];
        }

        return $menu;
    }

    public function company(): CompanyDetails
    {
        return CompanyDetails::current();
    }

    /**
     * The shop phone: Settings → Company details, else config('shop.fallback_phone'). Digits only.
     */
    public function phoneDigits(): string
    {
        return $this->company()->phoneDigits() ?? config('shop.fallback_phone');
    }

    public function phoneDisplay(): string
    {
        return (string) CompanyDetails::formatPhone($this->phoneDigits());
    }

    /**
     * "Become a dealer" (S5): the assistant bot's Main Mini App opened with the start parameter "dealer"
     * (t.me/<bot>?startapp=dealer), which marks the registration "wants dealer/integrator prices". Null when no
     * assistant bot username is configured: the shop then offers the call-back form instead.
     */
    public function dealerUrl(): ?string
    {
        $bot = ltrim((string) TelegramBots::assistantUsername(), '@');

        return $bot !== '' ? 'https://t.me/'.$bot.'?startapp='.self::DEALER_START_PARAM : null;
    }

    /**
     * The shop's Telegram news channel for "Subscribe on Telegram" (S5; config shop.telegram_channel_url, env
     * SHOP_TELEGRAM_CHANNEL_URL). Null hides the block. Only https://t.me/… links are used.
     */
    public function telegramChannelUrl(): ?string
    {
        $url = trim((string) config('shop.telegram_channel_url'));

        return str_starts_with($url, 'https://t.me/') && strlen($url) > strlen('https://t.me/') ? $url : null;
    }
}
