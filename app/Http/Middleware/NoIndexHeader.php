<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * X-Robots-Tag: noindex on every response of the route, rate-limit 429s included (it runs before the throttle:
 * bootstrap/app.php puts it ahead of ThrottleRequests in the priority list). Used by the shop search suggestions.
 */
class NoIndexHeader
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
