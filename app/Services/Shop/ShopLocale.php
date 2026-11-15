<?php

namespace App\Services\Shop;

use App\Http\Middleware\FlattenShopQuery;
use App\Http\Middleware\SetShopLocale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Per-language shop URLs (user, 2026-10-30): the default language (config('crm.default_locale'), uz) at /, the others
 * under /{locale}/ (/ru/catalog/receipt, /en/product/...). The URL decides a shop page's language, not the session.
 *
 * Every shop route exists once per language, named "{locale}.shop.*". Code keeps calling route('shop.category', ...):
 * there is no route by that name, so Laravel's missing-route resolver (AppServiceProvider) hands it to resolve(),
 * which builds the URL in the current language. url() builds it in a given one (language switch, hreflang).
 *
 * The visitor is never redirected to another language. When their saved choice (the shop switch's cookie, their
 * profile language, the CRM login switch) or else the browser's Accept-Language names another supported language,
 * the layout offers that version in a small dismissible bar (suggestedLocale()).
 */
class ShopLocale
{
    /** The shop language switch remembers the visitor's pick here (set by resources/js/shop.js, one year). */
    public const COOKIE = 'shop_locale';

    /** Route names this class localises. */
    private const NAME_PREFIX = 'shop.';

    /**
     * @return list<string>
     */
    public static function locales(): array
    {
        return config('crm.locales');
    }

    public static function defaultLocale(): string
    {
        return (string) config('crm.default_locale');
    }

    public static function isSupported(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::locales(), true);
    }

    /**
     * The URL prefix of a language: none for the default one.
     */
    public static function prefix(string $locale): string
    {
        return $locale === self::defaultLocale() ? '' : $locale;
    }

    /**
     * Register the shop routes once per language: prefixed (except the default language), named "{locale}.", with the
     * page language fixed by SetShopLocale (which Livewire re-applies on component updates, see AppServiceProvider)
     * and list-shaped query params (?brand[]=x) redirected to their comma-joined form (FlattenShopQuery).
     */
    public static function routes(Closure $routes): void
    {
        foreach (self::locales() as $locale) {
            Route::middleware([SetShopLocale::class.':'.$locale, FlattenShopQuery::class])
                ->prefix(self::prefix($locale))
                ->name($locale.'.')
                ->group($routes);
        }
    }

    /**
     * The missing-route resolver: "shop.*" names resolve to the current language's route.
     */
    public static function resolve(string $name, mixed $parameters, bool $absolute): ?string
    {
        if (! str_starts_with($name, self::NAME_PREFIX)) {
            return null;
        }

        $locale = self::isSupported(App::getLocale()) ? App::getLocale() : self::defaultLocale();

        return self::url($name, $parameters, $locale, $absolute);
    }

    /**
     * A shop route's URL in the given language (the current one when null).
     */
    public static function url(string $name, mixed $parameters = [], ?string $locale = null, bool $absolute = true): ?string
    {
        $locale = self::isSupported($locale) ? $locale : (self::isSupported(App::getLocale()) ? App::getLocale() : self::defaultLocale());
        $route = Route::getRoutes()->getByName($locale.'.'.$name);

        return $route === null ? null : app('url')->toRoute($route, $parameters, $absolute);
    }

    /**
     * The shop route name without its language ("ru.shop.category" → "shop.category"), or null for other routes.
     */
    public static function baseName(?string $routeName): ?string
    {
        if ($routeName === null) {
            return null;
        }

        foreach (self::locales() as $locale) {
            if (str_starts_with($routeName, $locale.'.'.self::NAME_PREFIX)) {
                return Str::after($routeName, $locale.'.');
            }
        }

        return null;
    }

    /**
     * The current shop page in every language: locale => URL. $withQuery keeps the query string (the language switch);
     * hreflang and canonical links leave it out. Empty when the request isn't a shop page.
     *
     * @return array<string, string>
     */
    public static function alternates(Request $request, bool $withQuery = false): array
    {
        $route = $request->route();
        $base = $route instanceof RoutingRoute ? self::baseName($route->getName()) : null;

        if ($base === null) {
            return [];
        }

        // Only the URI's own parameters: route defaults (e.g. a finder's mode) would otherwise turn into a query string.
        $parameters = array_intersect_key($route->parameters(), array_flip($route->parameterNames()));
        $query = $withQuery ? $request->getQueryString() : null;
        $urls = [];

        foreach (self::locales() as $locale) {
            $url = self::url($base, $parameters, $locale);

            if ($url !== null) {
                $urls[$locale] = $url.($query ? '?'.$query : '');
            }
        }

        return $urls;
    }

    /**
     * Another language this visitor probably prefers, or null: their saved choice (the shop switch cookie, the
     * signed-in user's profile language, the CRM login switch), else the first supported language of Accept-Language.
     */
    public static function suggestedLocale(Request $request): ?string
    {
        $preferred = self::savedChoice($request) ?? self::browserLocale($request);

        return $preferred !== null && $preferred !== App::getLocale() ? $preferred : null;
    }

    public static function savedChoice(Request $request): ?string
    {
        foreach ([
            $request->cookie(self::COOKIE),
            $request->user()?->locale,
            $request->hasSession() ? $request->session()->get('locale') : null,
        ] as $choice) {
            if (self::isSupported($choice)) {
                return $choice;
            }
        }

        return null;
    }

    public static function browserLocale(Request $request): ?string
    {
        if (! $request->headers->has('Accept-Language')) {
            return null;
        }

        foreach ($request->getLanguages() as $language) {
            $primary = strtolower(Str::before(str_replace('-', '_', $language), '_'));

            if (self::isSupported($primary)) {
                return $primary;
            }
        }

        return null;
    }
}
