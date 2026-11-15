<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    /**
     * Signed-in users get the language from their profile. Guests (the login
     * page) get the one picked on the login switcher, else the app default.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $locale = $user !== null
            ? $user->preferredLocale()
            : ($request->hasSession() ? $request->session()->get('locale') : null);

        if (in_array($locale, config('crm.locales'), true)) {
            App::setLocale($locale);
        }

        return $next($request);
    }
}
