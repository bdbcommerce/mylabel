<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anti-enumeration for customer links (user, 2026-10-19): an IP that gets MAX_NOT_FOUND "not found" responses on
 * /offer/* within an hour is refused (429) on every /offer/* URL for the rest of that hour. The hour is a fixed
 * window from the IP's first 404. Link-preview bots count like anyone else. Only on the /offer group, so staff
 * pages under /crm are never affected. Runs inside PublicOfferHeaders, so the 429 carries the privacy headers.
 */
class BlockOfferEnumeration
{
    public const MAX_NOT_FOUND = 20;

    public const WINDOW_SECONDS = 3600;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = self::key($request);

        if (RateLimiter::tooManyAttempts($key, self::MAX_NOT_FOUND)) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => RateLimiter::availableIn($key),
            ]);
        }

        $response = $next($request);

        if ($response->getStatusCode() === Response::HTTP_NOT_FOUND) {
            RateLimiter::hit($key, self::WINDOW_SECONDS);
        }

        return $response;
    }

    public static function key(Request $request): string
    {
        return 'offer-not-found:'.$request->ip();
    }
}
