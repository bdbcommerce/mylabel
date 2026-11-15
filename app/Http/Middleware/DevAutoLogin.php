<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Local-development convenience: signs guests in as a real seeded staff user
 * so /crm can be browsed without the login form. Permission gates still apply
 * to that user. Requires CRM_DEV_AUTOLOGIN=true AND APP_ENV=local, so it can
 * never activate in production even if the flag is copied there.
 */
class DevAutoLogin
{
    public static function isEnabled(): bool
    {
        return app()->environment('local') && config('crm.dev_autologin') === true;
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (self::isEnabled() && Auth::guard('web')->guest() && self::isCrmRequest($request)) {
            $user = User::where('email', config('crm.dev_user_email'))->first();

            if ($user !== null) {
                Auth::guard('web')->login($user);
            }
        }

        return $next($request);
    }

    /**
     * Only /crm pages, and Livewire update requests whose every component was rendered on a /crm page: never the
     * storefront (its filters are Livewire calls too) or the public offer link, which are for guests.
     *
     * A Livewire update is told apart by its components' snapshot `memo.path`: the path of the page the component
     * was first rendered on, which Livewire keeps for the component's whole life (and re-applies that route's
     * middleware with). It is part of the checksummed snapshot and names the component's own page, unlike the Referer,
     * which browsers may trim or drop (Referrer-Policy, no-referrer on /offer). Other /livewire*
     * requests (file uploads, assets) carry no components and never sign anyone in: the CRM page that made them
     * already did.
     */
    private static function isCrmRequest(Request $request): bool
    {
        if ($request->is('crm', 'crm/*')) {
            return true;
        }

        if (! $request->is('livewire*') || ! $request->isMethod('POST')) {
            return false;
        }

        $components = $request->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            $snapshot = is_array($component) && is_string($component['snapshot'] ?? null) ? json_decode($component['snapshot'], true) : null;
            $path = is_array($snapshot) ? ($snapshot['memo']['path'] ?? null) : null;

            if (! is_string($path) || ! self::isCrmPath($path)) {
                return false;
            }
        }

        return true;
    }

    private static function isCrmPath(string $path): bool
    {
        $path = trim($path, '/');

        return $path === 'crm' || str_starts_with($path, 'crm/');
    }
}
