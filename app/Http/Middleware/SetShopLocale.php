<?php

namespace App\Http\Middleware;

use App\Services\Shop\ShopLocale;
use App\Services\Shop\Storefront;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shop pages: the language is the URL's (/ = default, /ru/…, /en/…), whatever the session or profile says. Runs after
 * SetLocale (route middleware follow the web group) and is a Livewire persistent middleware, so a component update
 * from /ru/catalog/… renders in Russian too.
 */
class SetShopLocale
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $locale): Response
    {
        if (ShopLocale::isSupported($locale)) {
            App::setLocale($locale);
        }

        $response = $next($request);

        // A staff theme preview (S6, ?theme_preview=) is never cached.
        if ($request->query->has('theme_preview') && app(Storefront::class)->themePreview() !== null) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
