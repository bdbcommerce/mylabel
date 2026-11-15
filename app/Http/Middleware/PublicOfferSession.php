<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Customer link pages (/offer/*) get their own short session (addendum A4.12): a separate cookie scoped to
 * /offer, stored in the cookie itself, ~2 hours. It only carries the CSRF token and the one-time success
 * screen. Staff sessions stay long and are never touched: a database-session GC run with a 2-hour lifetime
 * would otherwise delete every staff session idle for 2 hours. Runs before StartSession (first in "web").
 */
class PublicOfferSession
{
    public const LIFETIME_MINUTES = 120;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('offer/*')) {
            // Kept so StaffViewer can still recognise a signed-in staff member from the main session cookie.
            $request->attributes->set('staff_session', ['driver' => config('session.driver'), 'cookie' => config('session.cookie'), 'table' => config('session.table')]);

            config([
                'session.driver' => 'cookie',
                'session.cookie' => 'offer_session',
                'session.path' => '/offer',
                'session.lifetime' => self::LIFETIME_MINUTES,
                'session.expire_on_close' => false,
            ]);
        }

        return $next($request);
    }
}
